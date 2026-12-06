=== JualKirim Invoice Gateway ===
Tags: woocommerce, payment-gateway, invoice, qris, indonesia
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

== Description ==

JualKirim Invoice Gateway connects WooCommerce stores to the JualKirim payment and invoicing service.

When a customer checks out and selects JualKirim, the plugin sends the order and billing details to the JualKirim API, creates an invoice, and redirects the customer to the hosted payment page. The plugin periodically checks invoice status through the API and updates the related WooCommerce order when the invoice reaches a recognized final status.

The plugin also includes an administration page for creating and managing manual JualKirim invoices.

= Features =

* Create a JualKirim invoice from WooCommerce checkout.
* Redirect customers to the hosted JualKirim payment page.
* Synchronize invoice status with WooCommerce orders using WP-Cron.
* View JualKirim invoice details from the WordPress dashboard and WooCommerce order details.
* Create manual invoices from the JualKirim dashboard menu.
* Review recent manual invoices and refresh their status.
* Send API credentials from the WordPress server over HTTPS.

= Get started with JualKirim =

A JualKirim organization account and API credentials are required.

1. Register or sign in at https://app.jualkirim.com/.
2. Create or activate your organization.
3. Contact JualKirim support through WhatsApp at +62 895-6222-61927 to request your Organization ID, Organization X-API-KEY, and WordPress API Secret.
4. In WordPress, open **JualKirim > Pengaturan API**.
5. Enter the API Base URL, WordPress API Secret, Organization X-API-KEY, and the settlement settings supplied by JualKirim.
6. Open **WooCommerce > Settings > Payments** and enable **JualKirim Invoice**.
7. Review the [JualKirim Terms and Conditions](https://www.jualkirim.com/terms-and-conditions).

Keep your Organization ID and API credentials private. Do not publish them in your store pages, JavaScript, source control, or support screenshots.

== Installation ==

1. Make sure WordPress and WooCommerce are installed and active.
2. Upload the plugin ZIP through **Plugins > Add New Plugin > Upload Plugin**, or install it from the WordPress Plugin Directory after it has been approved.
3. Activate **JualKirim Invoice Gateway**.
4. Open **JualKirim > Pengaturan API** and configure your credentials.
5. Enable **JualKirim Invoice** in **WooCommerce > Settings > Payments**.

== Frequently Asked Questions ==

= Do I need a JualKirim account? =

Yes. Register at https://app.jualkirim.com/ and contact support through WhatsApp at +62 895-6222-61927 to obtain the credentials required for the integration.

= Where do I get my Organization ID and API Key? =

Register or sign in at https://app.jualkirim.com/, then contact JualKirim support at https://wa.me/62895622261927. Ask for your Organization ID, Organization X-API-KEY, and WordPress API Secret.

= Does this plugin process card or bank details on my WordPress website? =

No. The plugin creates an invoice through the JualKirim API and redirects the customer to the hosted JualKirim payment page. Payment processing is handled by JualKirim and its supported payment providers.

= How are WooCommerce orders marked as paid? =

The plugin checks invoice status through the JualKirim API on a scheduled WP-Cron task. A recognized paid status triggers WooCommerce's payment completion flow. A redirect back to the store is not treated as proof of payment.

= Why is an order status not updating immediately? =

Invoice status synchronization uses WP-Cron and normally runs every 15 minutes. WP-Cron is triggered by site visits. Stores with low traffic should configure a server cron job to call wp-cron.php.

= Does it support the WooCommerce Checkout Block? =

This release registers the payment method for the classic WooCommerce checkout. A separate Checkout Block payment-method integration is not included in this version.

= Which API credentials are required? =

The integration currently uses a WordPress API Secret sent in the X-WORDPRESS-API-KEY header and an Organization X-API-KEY sent in the X-API-KEY header. The Organization ID should be provided to JualKirim support when requesting or verifying the integration credentials.

= Where can I read JualKirim's terms and conditions? =

Read the [JualKirim Terms and Conditions](https://www.jualkirim.com/terms-and-conditions).

== External Services ==

This plugin connects to the JualKirim service to create invoices and retrieve invoice details and payment status.

* Service: JualKirim.
* Website: https://app.jualkirim.com/
* API endpoint: https://app.jualkirim.com/api/v1/
* Data sent when creating a WooCommerce invoice may include the customer's name, email address, phone number, billing address, order items, quantities, prices, discounts, taxes, invoice dates, and order reference.
* The plugin sends API credentials in HTTPS request headers.
* The plugin retrieves invoice details and status using the invoice ID.
* Manual invoice creation sends the customer and invoice details entered by the store administrator.

A JualKirim account and API credentials are required for the service to work. The service processes the information according to the merchant's agreement with JualKirim.

== Privacy ==

When a customer chooses JualKirim at checkout, relevant order and billing information is transmitted from the merchant's WordPress server to JualKirim to create the payment invoice. Invoice identifiers, status, and payment links are stored in WooCommerce order metadata. Manual invoice records are stored in a custom WordPress database table.

The merchant is responsible for informing customers about this data transfer in the store's privacy policy and for complying with applicable privacy requirements.

== Changelog ==

= 1.2.2 =
* Removed the Plugin URI header to avoid matching the author website URI; retained the JualKirim author website.

= 1.2.1 =
* Added a link to JualKirim Terms and Conditions in the API settings onboarding notice and readme.

= 1.2.0 =
* Added JualKirim registration and credential onboarding information to the API settings page.
* Improved API credential handling so saved secrets are not prefilled into the settings form.
* Require HTTPS for the API endpoint and use WordPress safe HTTP requests without redirects.
* Avoid adding duplicate order notes when the invoice status has not changed.
* Declared WooCommerce High-Performance Order Storage compatibility.
* Updated WordPress.org readme metadata and service disclosures.

= 1.1.0 =
* Added invoice detail page using GET /api/v1/invoices/{id}.
* Added invoice and settlement information to the dashboard.
* Added manual invoice status refresh.


== Changelog ==

= 1.2.3 =
* Fix WordPress.org readme Tested up to header.
* Align plugin text domain with the directory slug.
* Replace timezone-sensitive date() calls with WordPress timezone-aware date handling.
* Escape invoice detail output at the point of rendering.

= 1.2.4 =
* Declare GPLv2 or later license and license URI for WordPress.org submission.

= 1.2.5 =
* Correct malformed readme metadata and explicitly declare GPLv2 or later licensing.
