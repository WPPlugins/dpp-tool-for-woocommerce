=== DPP-Tool for WooCommerce ===
Contributors: dpptool
Tags: digital product passport, dpp, woocommerce, qr code, espr
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create and update digital product passports for your WooCommerce products with your DPP-Tool account, and show the link and QR code on product pages.

== Description ==

DPP-Tool for WooCommerce connects your shop to [DPP-Tool](https://dpp-tool.com/), a service that publishes digital product passports: a public page per product, a QR code and, when the product has a valid GTIN, a GS1 Digital Link.

The plugin takes the product data you already keep in WooCommerce, sends the fields you choose to your DPP-Tool account, and keeps the passport address on the product.

**What it does**

* Stores your DPP-Tool API key encrypted, never shows it again after saving, and tests the connection (it shows the plan behind the key and whether the key can write).
* Maps WooCommerce data to passport fields on a single screen: name, SKU, GTIN/EAN (the WooCommerce "GTIN, UPC, EAN or ISBN" field or an attribute), brand, description, weight, dimensions, main image and any product attribute.
* Creates or updates a passport on demand: a button on the product screen, and a bulk action in the product list.
* Optionally sends changes in the background each time a published product is saved. Saving a product never waits for DPP-Tool.
* Shows the sync status and the exact reason of any error in the product list and on the product screen.
* Shows a "Digital product passport" box with the link and the QR code on the product page, through an automatic position (classic and block themes), a block or the `[dpptool_passport]` shortcode. Display is off until you turn it on.
* Respects the API limits: background jobs run through Action Scheduler (part of WooCommerce), spaced to stay under your hourly budget, paused until the time DPP-Tool announces when the budget is spent or after a "too many requests" answer, and retried with increasing delays after a server or network error.
* Never creates the same product twice: each product is identified by its SKU (or WooCommerce id) in DPP-Tool, and creations carry an idempotency key, so a retry after a lost answer is harmless. One call creates the product or updates the one that already holds the reference.

**What this version does not do**

* No battery passports per serial number (Regulation (EU) 2023/1542). Use the DPP-Tool dashboard or API for batteries.
* No packaging declarations.
* No restricted data (information reserved to authorities or professionals): everything the plugin sends is meant for the public passport.
* No separate passport per variation: a variable product gets one passport.
* Deleting or trashing a product in WooCommerce does not delete its passport in DPP-Tool (printed QR codes keep working); manage it from DPP-Tool.

It is designed for the general case: textiles, furniture, electronics and other consumer goods.

**Your responsibility**

The plugin transmits the data you enter in WooCommerce. It does not check whether a passport meets any legal requirement, and using it does not make a product compliant with any regulation. The content of each passport remains the responsibility of the seller or manufacturer that publishes it.

**Requirements**

* WooCommerce 9.2 or later (the GTIN field appeared in 9.2; brands in 9.6).
* A DPP-Tool account with API access: the API starts with the Micro plan (7 EUR per month excluding VAT, 100 products, price on 20 December 2026; check https://dpp-tool.com/ for current prices). The free plan has no API. Custom fields (for values without a standard field, such as dimensions) need the Pro plan or higher.

== External services ==

This plugin is a connector to a third-party service, DPP-Tool (https://dpp-tool.com/), published by METIS SAS. It does not work without a DPP-Tool account that has API access.

It calls the DPP-Tool API (https://dpp-tool.com/api) to create and update digital product passports.

* **When:** only when you test the connection, when you click "Create passport now" / "Update passport now" or use the bulk action, and, if you turn on automatic sync, in the background after a published product is saved. Nothing is sent when the plugin is merely active, and nothing is sent when a visitor browses your shop.
* **What is sent:** your API key (Authorization header) and the product fields you mapped, for example name, SKU, GTIN, brand or manufacturer, materials, description, weight, the address of the main image (DPP-Tool downloads that image once and stores its own copy) and the SKU or product id used as reference. The plugin name and version are sent in the user agent. Nothing about your customers, orders or visitors is sent.
* **QR code:** after a successful update, the plugin downloads the passport's QR code image once from the address DPP-Tool returns, and stores it on your site. Visitors' browsers load it from your site, so showing the box sends nothing to DPP-Tool. A visitor who clicks the passport link goes to the passport page hosted by DPP-Tool (or on your own domain, if you set one up in DPP-Tool).

DPP-Tool terms of service: https://dpp-tool.com/en/legal/terms/
DPP-Tool privacy policy: https://dpp-tool.com/en/legal/privacy/

The plugin contains no analytics, no tracking, no advertising and no referral links.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. In DPP-Tool, open Dashboard > Settings and create an API key with "Read and write" access (paid plan, Micro or higher). Copy it: DPP-Tool shows it only once.
3. In WordPress, go to WooCommerce > DPP-Tool, paste the key, save, then click "Test the connection".
4. Open the "Field mapping" tab. Choose the default sector, enter your legal manufacturer name, and check which WooCommerce value goes into each passport field.
5. Open a product and click "Create passport now" in the "Digital product passport" box, or select several products in the list and choose "Create or update digital passports".
6. To show the passport on product pages, open the "Product page" tab, turn display on and choose a position. The positions work with classic themes and with the WooCommerce single product template of block themes; you can also place the "DPP-Tool passport" block or the `[dpptool_passport]` shortcode yourself.

== Frequently Asked Questions ==

= Does this plugin make my products compliant? =

No. It sends the data you provide to DPP-Tool, which publishes it. Whether a passport is required for your products, and what it must contain, depends on the rules that apply to them. The seller or manufacturer remains responsible for the content.

= Do I need a paid DPP-Tool plan? =

Yes. The DPP-Tool API is available from the Micro plan. The free plan cannot be used through the API.

= What happens if DPP-Tool is down or slow? =

Nothing blocks your shop. Saving a product only queues a background job. The job is retried after 1, 5, 15 and 60 minutes; after five failures the product shows an error and you can retry with one click.

= What happens if I hit the hourly limit of my plan? =

The plugin pauses for the time DPP-Tool asks (one minute), then continues. Background jobs are spaced according to the "Requests per hour" setting; keep it below your plan's limit (120 per hour on Micro and Starter).

= Will a product be created twice if I reinstall the plugin or restore a backup? =

No. Each product is sent with a reference (its SKU, or its WooCommerce id when it has no SKU) that is unique in your DPP-Tool account. If the product already exists there, the plugin finds it and updates it.

= Does every save create a new passport version? =

Only when the data sent actually changes. Unchanged products are not sent again, and DPP-Tool does not seal a new version when a resend carries nothing new.

= Where are the description and the weight? =

Map the description and the net weight in the field mapping table: they are standard fields on every plan with API access. The weight is sent as a number with its unit (g, kg, lb, oz or t). Dimensions have no standard field: create a custom field in DPP-Tool (Pro plan and above) and map it in the "DPP-Tool custom fields" table.

= My GTIN is not sent. Why? =

The plugin sends only GTINs that pass the GS1 check digit test (8, 12, 13 or 14 digits). The product screen shows a warning with the value that was refused.

= Can I keep the API key out of the database? =

Yes. Add `define( 'DPPTOOL_API_KEY', 'your key' );` to wp-config.php. The settings screen then shows that the key comes from wp-config.php.

= What is removed when I delete the plugin? =

Its settings, the encrypted key, the pending jobs and the passport data stored on your products. Passports already published in DPP-Tool are kept, so printed QR codes keep working.

== Screenshots ==

1. Connection tab: the saved key is masked, and the connection test shows the plan behind the key.
2. Field mapping: each passport field and the WooCommerce value it receives.
3. Product screen: the "Digital product passport" box with status and link.
4. Product page: the passport box with its QR code.

== Changelog ==

= 0.1.3 =
* Admin notices: the "WooCommerce is needed" message appears on the Plugins screen only, and every notice can be dismissed.

= 0.1.2 =
* A description or net weight emptied in WooCommerce is now cleared on DPP-Tool at the next sync, including for products synced by an earlier version.
* Bundled French and German translations regenerated.

= 0.1.1 =
* Aligned with the final DPP-Tool connector API: single-call create or update, connection test showing plan and key access, rate-limit headers, error codes, description and net weight fields.

= 0.1.0 =
* First version: API key, field mapping, passport creation and update (single, bulk, automatic), status and errors, background queue with limits and retries, product page block, shortcode and positions, French and German translations.

== Upgrade Notice ==

= 0.1.3 =
Admin notices limited to the screens where they are useful.

= 0.1.2 =
Fields emptied in WooCommerce (description, net weight) are now cleared on DPP-Tool too.

= 0.1.1 =
Uses the final DPP-Tool connector API. Description and net weight can now be mapped on every plan with API access.

= 0.1.0 =
First version.
