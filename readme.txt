=== Moksa for WooCommerce ===
Contributors: moksa0923
Tags: woocommerce, taiwan, payment, shipping, invoice
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.39.9
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Requires Plugins: woocommerce
WC requires at least: 9.9
WC tested up to: 11.4

A Taiwan e-commerce toolkit for WooCommerce. Bundles Taiwanese payment, shipping and e-invoice integrations.

== Description ==

A Taiwan-focused WooCommerce extension. Toggleable modules cover ECPay (綠界), NewebPay (藍新), SmilePay (速買配), LINE Pay, PAYUNi (統一金流), PayNow (立吉富), PChomePay (支付連), TapPay and Shopline Payments for payments; ECPay, NewebPay, SmilePay, PAYUNi and PayNow for convenience-store + home-delivery shipping, plus Kerry TJ (嘉里大榮) and SF Express (順豐) home delivery; ezPay, ECPay, SmilePay, PayNow and AMEGO for Taiwan e-invoicing.

Enable only the providers you need from a single settings page — payment, shipping and invoice modules are fully independent and can be mixed in any combination.

HPOS-native, Block Checkout-native, PHP 8.2+ strict-typed, GPLv3, no premium gating.

= Moksa AI assistant =

Built on the WordPress 7.0 AI Client, Moksa AI is an optional in-admin chat assistant that lets you run common store tasks in natural language: find orders by invoice / shipping / payment number, look up order details and counts, change order status (single or batch), add order notes, issue / void / allowance e-invoices, create and print shipping labels, and enable or disable modules, individual payment methods and invoice issuing methods. For shipping methods it finds the right one and gives you the link to switch it on or off. Every action that changes data first shows a summary and waits for your explicit confirmation before it runs. The assistant uses whichever AI provider you connect under Settings → Connectors — the plugin never handles your AI keys, refunds, or credentials.

= WooCommerce Subscriptions =

With [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) installed, six payment methods can charge renewals automatically. Renewals need no extra setup once the method below is ready; what each one needs first:

* **TapPay credit card** — No extra setting. With 3D Secure on, free trials are not offered and customers cannot change their card themselves.
* **PAYUNi credit card** — Ask PAYUNi to enable the card token and background authorization services and register your server IP. Then tick Automatic renewals under Subscriptions in the PAYUNi settings (Payment section).
* **LINE Pay** — Ask LINE Pay to approve automatic payments for your store. Then tick Automatic renewals under Subscriptions in the LINE Pay settings.
* **Shopline Payments** — Enable Shopline Payments credit card (on-page). Shopline has to turn on payment notifications for your store; the address to send them is shown in the Shopline Payments settings.
* **ECPay saved card** — ECPay has to enable card binding (on-site payment 2.0) for your store. Turn on daily automatic capture in the ECPay dashboard, otherwise renewal payments are never captured. In the ECPay settings, tick ECPay credit card (saved for subscriptions) under Enabled payment methods, then enable it under WooCommerce → Settings → Payments. The card check amount for free trials is under Subscriptions in the ECPay settings.
* **NewebPay recurring payments** — Ask NewebPay to enable credit card recurring payments (定期定額) for your store. In the NewebPay settings, tick NewebPay recurring credit card under Enabled payment methods, then enable it under WooCommerce → Settings → Payments. NewebPay charges on its own schedule and notifies your store after each charge, so there is no notification address to set. One subscription schedule per order, with the same amount every period; mixing one-time products or different schedules in the cart hides this method. Under Subscriptions in the NewebPay settings, tick Mandate status changes only if NewebPay has enabled mandate changes for your store; it adds pausing and resuming. Cancelling always works.

Customers need an account to subscribe. Payment results reach your store at /wc-api/ addresses, so make sure a firewall or security plugin does not block them.

= Source =

Source code and issue tracker: [github.com/Moksa1123/moksa-for-woocommerce](https://github.com/Moksa1123/moksa-for-woocommerce).

== External Services ==

This plugin is a toolkit of optional integrations. Each integration only loads and only transmits data when you, the site administrator, explicitly enable that module and a customer chooses the corresponding payment / shipping / invoice option. No data is sent to any third party unless the relevant module is enabled and used. The plugin never sends data to Moksa or any analytics/telemetry service.

For every integration below, requests are made server-to-server over HTTPS using your own merchant credentials, and typically include the order number, order amount, buyer name, e-mail, phone, shipping/billing address, item descriptions, and (for e-invoices) the buyer tax ID or carrier number that the customer enters at checkout.

When a module is set to test/sandbox mode, requests go to the provider's corresponding staging hostname instead of the production one listed below (for example payment-stage.ecpay.com.tw, logistics-stage.ecpay.com.tw, einvoice-stage.ecpay.com.tw, ecpg-stage.ecpay.com.tw, ccore.newebpay.com, sandbox-api.payuni.com.tw, sandbox-api.pchomepay.com.tw, sandbox-api-pay.line.me, sandbox.tappaysdk.com, api-sandbox.shoplinepayments.com, cinv.ezpay.com.tw, test.paynow.com.tw, testinvoice.paynow.com.tw, ssl.smse.com.tw/api_test).

= Payment gateways =

These run when a customer selects the gateway at checkout (to create the payment) and when you query, capture, refund or void the payment from the order screen.

* **ECPay (綠界科技)** — credit card, ATM, CVS, barcode, installments, wallets. Endpoints: payment.ecpay.com.tw, ecpayment.ecpay.com.tw, ecpg.ecpay.com.tw (test mode: payment-stage.ecpay.com.tw, ecpayment-stage.ecpay.com.tw, ecpg-stage.ecpay.com.tw). The saved-card gateway for subscriptions loads ECPay's card form script from ecpg.ecpay.com.tw in the browser; card data goes straight to ECPay. Terms: https://support.ecpay.com.tw/10075/ — Privacy: https://www.ecpay.com.tw/CreditCard/Privacy
* **NewebPay (藍新金流)** — credit card, ATM, CVS, barcode, wallets. Endpoints: core.newebpay.com (test mode: ccore.newebpay.com). Terms: https://www.newebpay.com/website/Page/content/new_service_policy — Privacy: https://www.newebpay.com/website/Page/content/privacy
* **PAYUNi (統一金流)** — credit card, ATM, CVS, wallets. Endpoints: api.payuni.com.tw (test mode: sandbox-api.payuni.com.tw). Terms: https://www.payuni.com.tw/terms — Privacy: https://www.payuni.com.tw/privacy
* **PAYUNi embedded card form (UNi Embed)** — optional, off by default. When you choose to take PAYUNi card payments on the checkout page, the checkout page loads PAYUNi's official card form script from vendor.payuni.com.tw (test mode: sandbox-vendor.payuni.com.tw), as PAYUNi requires. The card number, expiry date and CVC are typed into PAYUNi's own form and sent straight to PAYUNi; they never reach your site. Your site sends PAYUNi your site address to get a form token, then the order number, amount, item names, the customer's email and IP address, and the e-invoice details from checkout (when PAYUNi e-invoicing is on) to authorise the payment. Same terms and privacy policy as above.
* **SmilePay (速買配)** — credit card, ATM, CVS, barcode. Endpoints: ssl.smse.com.tw (SmilePay's own API hostname — smse.com.tw and smilepay.net are both operated by the same company, 訊航科技 Shinhang Technology; its policies are published on the smilepay.net brand site; test mode uses the /api_test path on the same hostname). Terms: https://www.smilepay.net/em/servicepolicy.asp — Privacy: https://www.smilepay.net/em/servicepolicy.asp (SmilePay publishes a single combined service & personal-data-protection document, so both links point at that document)
* **PayNow (立吉富)** — credit card, ATM, CVS, installments. Endpoints: www.paynow.com.tw (test mode: test.paynow.com.tw). Terms: https://www.paynow.com.tw/PayNowUserAgreement.aspx — Privacy: https://www.paynow.com.tw/safepolicy.aspx
* **PChomePay (支付連)** — credit card, ATM, CVS, barcode. Endpoints: api.pchomepay.com.tw (test mode: sandbox-api.pchomepay.com.tw). Terms: https://www.pchomepay.com.tw/other/service_treaty — Privacy: https://web.pchomepay.com.tw/introduction/privacy
* **LINE Pay** — LINE Pay wallet. Endpoints: api-pay.line.me (test mode: sandbox-api-pay.line.me). Terms: https://terms2.line.me/linepay_TW_TermsofUse?lang=zh-Hant — Privacy: https://terms2.line.me/linepay_TW_PP
* **TapPay** — credit card via the TapPay Fields SDK loaded in the browser (js.tappaysdk.com). Card data is tokenised client-side; only the token reaches your server. Endpoints: prod.tappaysdk.com, js.tappaysdk.com (test mode: sandbox.tappaysdk.com). Terms: https://www.tappaysdk.com/taiwan-en/privacy-term — Privacy: https://www.tappaysdk.com/taiwan-en/privacy-term (TapPay publishes a single combined terms & privacy document, so both links point at that document)
* **Shopline Payments** — credit card, wallets. Endpoints: api.shoplinepayments.com (test mode: api-sandbox.shoplinepayments.com). The on-page card gateway loads Shopline's card form script from cdn.shoplinepayments.com in the browser; card data goes straight to Shopline Payments. Terms: https://book.shoplineapp.com/pages/shopline-payments-terms-and-conditions — Privacy: https://www.shopline.com/shopline-payments-privacy

= Shipping / logistics =

These run when a customer opens the convenience-store map at checkout (the store-selection map is hosted by the provider), when a shipment is created after an order is placed, and when you print a label or query shipment status.

* **ECPay Logistics (綠界物流)** — 7-11 / FamilyMart / Hi-Life / OK / home delivery. Endpoints: logistics.ecpay.com.tw (test mode: logistics-stage.ecpay.com.tw). Terms: https://support.ecpay.com.tw/10075/ — Privacy: https://www.ecpay.com.tw/CreditCard/Privacy
* **NewebPay Logistics (藍新物流)** — CVS / home delivery. Endpoints: core.newebpay.com (test mode: ccore.newebpay.com). Terms: https://www.newebpay.com/website/Page/content/new_service_policy — Privacy: https://www.newebpay.com/website/Page/content/privacy
* **PAYUNi Logistics (統一物流)** — 7-11 / home delivery (incl. cold chain). Endpoints: api.payuni.com.tw (test mode: sandbox-api.payuni.com.tw). Terms: https://www.payuni.com.tw/terms — Privacy: https://www.payuni.com.tw/privacy
* **PAYUNi Logistics returns (統一物流退貨)** — optional, off by default. Same endpoints and policies as above. When you create a 7-ELEVEN return code from the order page, the customer's name, the value of the goods, the return fee and (if linked) the original shipment number are sent to PAYUNi. When you book a T-Cat return pickup, the customer's name, mobile number and pickup address, the item description, temperature, parcel size, pickup date and time window, your note for the driver, the original shipment number (if any) and your store's name, phone and address are sent to PAYUNi. Nothing is sent until you click the button on the order page.
* **Kerry TJ Logistics (嘉里大榮物流)** — home delivery, optional, off by default. When you create, update or print a waybill or a shipment list, or book a return pickup from the order page or the order list, the recipient's name, phone, postcode and address, the number of pieces, ship date, temperature, your note, the order number, the cash-on-delivery amount (pay on delivery only) and your store's customer number, name, phone and address are sent to Kerry TJ. To look up delivery status (once an hour, and when you click "Check delivery status now"), only the waybill numbers are sent. Nothing is sent until you click a button, except the hourly status look-up, which you can turn off. Endpoints: api.kerrytj.com (waybills, labels, return pickups; test mode uses the /EDIEntranceTest path on the same hostname) and KerryTracingEDI.kerrytj.com (delivery status). Terms: https://www.kerrytj.com/zh/leagal.html — Privacy: https://www.kerrytj.com/zh/privacy.html
* **SF Express (順豐速運)** — home delivery within Taiwan, optional, off by default. Nothing is sent until you click a button on the order page. Creating a waybill sends the recipient's name, phone and address, your note, a reference made from the order number, the cash-on-delivery and insured amounts, and your store's SF Express account and sender details; other actions send only the waybill number or that reference, and status checks also send the last 4 digits of the recipient's phone. Your App Key and App Secret are first exchanged for an access token. Delivery updates that SF Express pushes to your store are accepted only with a valid signature. Endpoints: api-ifsp.sf.global (test: api-ifsp-sit.sf.global); labels are downloaded from the address SF Express returns. Terms: https://htm.sf-express.com/tw/tc/Customer_Zone/shipment_waybill_contract_terms/taiwan_send/ — Privacy: https://htm.sf-express.com/tw/tc/use_clause/privacy_policy.html
* **SmilePay Logistics (速買配物流)** — 7-11 / FamilyMart / home delivery. Endpoints: ssl.smse.com.tw (SmilePay's own API hostname; see the SmilePay entry above — same operator as smilepay.net; test mode uses the /api_test path on the same hostname). Terms: https://www.smilepay.net/em/servicepolicy.asp — Privacy: https://www.smilepay.net/em/servicepolicy.asp (single combined service & personal-data-protection document)

= E-invoice (Taiwan electronic invoicing) =

These run when an invoice is issued for an order (immediately on payment, on completion, or manually, per your setting) and when you void / issue an allowance / query an invoice. Data includes the order amount, item descriptions and the buyer's carrier number, donation code or company tax ID entered at checkout.

* **ECPay e-Invoice (綠界電子發票)** — Endpoints: einvoice.ecpay.com.tw (test mode: einvoice-stage.ecpay.com.tw). Terms: https://support.ecpay.com.tw/10075/ — Privacy: https://www.ecpay.com.tw/CreditCard/Privacy
* **ezPay e-Invoice (ezPay 電子發票)** — Endpoints: inv.ezpay.com.tw (test mode: cinv.ezpay.com.tw). Terms: https://www.ezpay.com.tw/info/Site_description/service_page/member — Privacy: https://www.ezpay.com.tw/info/Site_description/service_page/member (ezPay publishes a single combined membership & data-protection terms page, so both links point at that page)
* **SmilePay e-Invoice (速買配電子發票)** — Endpoints: ssl.smse.com.tw (SmilePay's own API hostname; see the SmilePay entry above — same operator as smilepay.net; test mode uses the /api_test path on the same hostname). Terms: https://www.smilepay.net/em/servicepolicy.asp — Privacy: https://www.smilepay.net/em/servicepolicy.asp (single combined service & personal-data-protection document)
* **PayNow e-Invoice (立吉富電子發票)** — Endpoints: invoice.paynow.com.tw (test mode: testinvoice.paynow.com.tw). Terms: https://www.paynow.com.tw/PayNowUserAgreement.aspx — Privacy: https://www.paynow.com.tw/safepolicy.aspx
* **AMEGO e-Invoice (光貿電子發票)** — Endpoints: invoice-api.amego.tw. Terms: https://invoice.amego.tw/term — Privacy: https://invoice.amego.tw/privacy

= Carrier tracking links (hyperlinks only — the plugin itself never contacts these hosts) =

When a shipment has a tracking number, the order screen renders a plain hyperlink to the carrier's own public parcel-tracking page. The plugin makes no HTTP request to any of these hosts and transmits no data to them; the shipment number only leaves your site if a person clicks the link, at which point the carrier's own terms and privacy policy apply in their browser:

* **T-Cat 黑貓宅配** (t-cat.com.tw, incl. the tracking link shown for PAYUNi home-delivery shipments) — Privacy: https://www.t-cat.com.tw/member/privacy.aspx
* **7-ELEVEN** (eservice.7-11.com.tw) — Privacy: https://www.7-11.com.tw/privacy.asp
* **7-ELEVEN pickup status via PAYUNi logistics** (tracking.shopmore.com.tw, operated by the Uni-President group for PAYUNi shipments) — service info: https://help.shopmore.com.tw/ ; the PAYUNi logistics policies above apply to the shipment itself
* **FamilyMart 全家** (fmec.famiport.com.tw), **Hi-Life 萊爾富** (www.hilife.com.tw), **OK Mart** (ecservice.okmart.com.tw) — public tracking pages of each chain; their site policies are linked from those pages
* **Chunghwa Post 中華郵政** (postserv.post.gov.tw) — Privacy: https://www.post.gov.tw/post/internet/Group/index.jsp?ID=156739569921

= Moksa AI assistant (optional, admin-only) =

When an administrator actively uses the in-admin Moksa AI assistant, the typed question and the store/order data needed to answer it (for example an order number, status, totals or invoice/shipping numbers) are sent to the AI provider you have connected in WordPress under **Settings → Connectors** — Anthropic, Google or OpenAI — through the WordPress 7.0 AI Client. This never happens automatically and only for the administrator using the assistant. The plugin does not store these conversations on any Moksa server, sends nothing to Moksa, and never transmits your AI provider keys (WordPress manages the connector credentials). The transmitted data is governed by the terms and privacy policy of the provider you choose: Anthropic — Terms: https://www.anthropic.com/legal/commercial-terms — Privacy: https://www.anthropic.com/legal/privacy ; Google — Terms: https://ai.google.dev/gemini-api/terms — Privacy: https://policies.google.com/privacy ; OpenAI — Terms: https://openai.com/policies/terms-of-use/ — Privacy: https://openai.com/policies/privacy-policy/

= MCP server (optional, off by default) =

This plugin can optionally expose a standards-compliant, stateless MCP (Model Context Protocol) endpoint on **your own site** at `/wp-json/moksa/v1/mcp`, shared with other Moksa plugins you have installed (the older `/wp-json/moksa-for-woocommerce/v1/mcp` address keeps working), so a standard MCP client you control (for example mcp-remote or Claude) can look up orders and reports through the WordPress REST API. This is **not a Moksa service and is not a phone-home**: nothing is sent to Moksa, the endpoint only runs on your server and only exposes the plugins' own WordPress Abilities. It is **off by default** and must be turned on under WooCommerce → Moksa AI → Settings. Access requires authentication with a WordPress Application Password for a user that has the "edit orders" capability (use a dedicated, limited account). By default only read-only tools are exposed. You can tick individual order changes that external AI may carry out, such as changing an order status or issuing an e-invoice; all are off by default. A ticked change is carried out only after the AI receives a summary and a one-time confirmation token and sends the token back within 10 minutes. Each account may change a limited number of orders per hour (20 by default), and changes to store settings are never offered. Every request is permission-checked on your server.

== Installation ==

= Minimum Requirements =

* PHP 8.2+
* WordPress 7.0+
* WooCommerce 9.9+

= Setup =

1. Install and activate the plugin.
2. Go to **WooCommerce → Settings → Moksa for WooCommerce** to enable the modules you need.
3. Configure the credentials for each enabled provider on its dedicated tab.

== Frequently Asked Questions ==

= Does it work with WPSubscription? =

With [WPSubscription](https://wordpress.org/plugins/subscription/) installed, PAYUNi credit card and NewebPay recurring payments can charge its renewals too, using the same settings as above. NewebPay recurring payments work for one subscription per order with no free trial or shipping fee; a sign-up fee is paid by card with the first payment. To stop customers buying a subscription together with other products, tick "Check out subscriptions on their own" in the NewebPay settings. If WPSubscription hides every other payment method for subscriptions, the cart explains why NewebPay recurring payments cannot be used instead of showing no payment methods. Leave subscription products out of automatically applied coupons, because a coupon that changes the first payment stops NewebPay recurring payments. A paid renewal reactivates the subscription straight away, so you can keep the order in Processing until it ships.

= Does it work with the Block-based Checkout? =

Yes. All payment methods, the convenience-store picker and the e-invoice fields work in the Checkout block as well as in the classic checkout.

= Is it HPOS-compatible? =

Yes. It works with both High-Performance Order Storage (HPOS) and the older posts-based order storage, and reads and writes order data only through the WooCommerce order API.

= Does it work with WooCommerce Subscriptions? =

Yes. TapPay, PAYUNi credit card, LINE Pay, Shopline Payments (card), ECPay (saved card) and NewebPay (recurring payments) can charge renewals automatically. See "WooCommerce Subscriptions" in the description for what each one needs.

= Does it work with WPSubscription? =

Yes, with PAYUNi credit card and NewebPay recurring payments. See "WPSubscription" in the description.

= Can I mix providers? =

Yes. Payment, shipping and invoice modules are fully independent — any combination works.

= What is the Moksa AI assistant and what does it need? =

It is an optional in-admin chat assistant for managing orders, e-invoices, shipping labels and module settings in natural language. It requires WordPress 7.0 (for the built-in AI Client) and an AI provider connected under **Settings → Connectors**; enable it under the plugin's Advanced settings. Every action that changes data first asks for your confirmation, and the assistant can never read or change your provider credentials, switch sandbox/live mode, or issue refunds.

= Can external AI tools connect to my store over MCP? =

Yes, optional and off by default. Turn it on under **WooCommerce → Moksa AI → Settings → "Enable the MCP server"**. The plugin then serves a standards-compliant, stateless MCP (Model Context Protocol) endpoint at `/wp-json/moksa/v1/mcp` that any standard MCP client (for example mcp-remote or Claude) can connect to directly — no bridge required. The older address `/wp-json/moksa-for-woocommerce/v1/mcp` still works.

Authentication uses a WordPress Application Password for a user that has the "edit orders" capability; use a dedicated, limited account rather than an administrator. Connect your client to the endpoint with an `Authorization: Basic <base64 of username:application-password>` header. By default only read-only tools (look up orders, reports, settings overview) are exposed. Under "Changes external AI may carry out (MCP)" you can tick individual order changes, such as changing an order status, issuing or voiding an e-invoice, or creating a shipment; all are off by default. The AI first gets a summary and a one-time confirmation token, and the change is carried out only when it sends that token back. E-invoices and shipments created this way go to your provider and cannot be taken back. Every request is permission-checked on the server.

= Can customers enter their PAYUNi card details without leaving my site? =

Yes. Ask PAYUNi to enable the embedded card form (UNi Embed) for your store, with your site address as the allowed domain and your server IP registered. Then, with the separate display style, set "Where customers enter the card" to "On the checkout page" in the PAYUNi payment settings and click "Test connection". Subscriptions also need PAYUNi's card agreement service. If the bank asks for 3-D Secure, the customer is sent to the bank's check and comes back. If the form cannot load, the customer can still pay on the PAYUNi payment page. Instalments and other PAYUNi payment methods still go to PAYUNi.

= How do PAYUNi returns work? =

With PAYUNi shipping, you can create a 7-ELEVEN return code or book a T-Cat return pickup from the order page. First ask PAYUNi to enable the back-end logistics API for your store (7-ELEVEN return codes also need 7-ELEVEN merchant shipping), then turn on the return options under the PAYUNi shipping settings. The customer enters the 12-digit return code at an ibon kiosk to print the return slip; a T-Cat driver collects T-Cat returns from the address you enter. PAYUNi cannot cancel a return once it is created, and an unused 7-ELEVEN return code expires after its deadline. Returns never change the order status or refund the customer; return tracking updates are added as order notes.

= I am moving my store to another host. What should I do about my credentials? =

The PAYUNi HashKey/HashIV and the LINE Pay Channel Secret are stored encrypted with a key taken from the security keys in wp-config.php (AUTH_KEY). Many hosts and migration tools generate new security keys, and then those credentials can no longer be decrypted: the plugin treats them as empty, so PAYUNi and LINE Pay stop working until you enter them again, and an error notice in the dashboard lists them. To avoid this, before you move add `define( 'MOKSAFOWO_VAULT_KEY', '...' );` to wp-config.php on the new host, with the AUTH_KEY value from the old host, and keep that line from then on: credentials saved later are encrypted with it too. If you have already moved, enter the credentials again in the settings.

= Can I add my own checks before a NewebPay notice changes an order? =

Yes. After a NewebPay notice has been verified and decrypted, and before it changes anything on the order, the plugin runs the `moksafowo_newebpay_accept_notification` filter with four arguments: `true`, the decrypted notice (array), the order (`WC_Order`) and where it came from (`notify` for the background notice, `customer` for the customer's browser returning after the payment details were issued). Return `false` or a `WP_Error` and the notice is not processed: the order stays as it is, a warning is logged, and a background notice is answered with HTTP 400 so NewebPay sends it again later. Notices whose merchant ID does not match the one in your settings are always rejected.

= What happens to my data when I delete the plugin? =

Deleting the plugin removes its settings, the customer-service messages and the order-number search index. The payment transaction IDs, e-invoice numbers, tracking numbers and pickup stores saved on your orders are kept, because they are part of your trading records. Saved card credentials that could charge a customer again (used for subscriptions) are removed from the orders.

= I am upgrading from 1.21 or earlier. Do I need to do anything? =

Update to 1.28 first and let it run for a day. That version moves customer-service messages from the old tables to the new storage in the background (you can follow it under WooCommerce > Status > Scheduled Actions). From 1.29 the plugin no longer reads the old tables, so messages that were never moved are not shown. The order-number search index does not need this: it is rebuilt from your orders in the background.

= Can I delete the old tables? =

Yes, once customer-service messages have moved (see above). Versions before 1.22 stored data in three tables: `{prefix}moksafowo_order_lookup`, `{prefix}moksafowo_cs_threads` and `{prefix}moksafowo_cs_messages`, where `{prefix}` is your database table prefix (often `wp_`). The plugin no longer uses them and does not delete them for you. Back up your database first, then remove them with your host's database tool (for example phpMyAdmin), or with WP-CLI: `wp db query "DROP TABLE IF EXISTS wp_moksafowo_order_lookup, wp_moksafowo_cs_threads, wp_moksafowo_cs_messages"` (replace `wp_` with your prefix).

== Screenshots ==

1. Modules overview — enable only the payment, shipping and e-invoice integrations you need, all from one settings page.
2. Block-based Checkout rendering Taiwanese payment methods natively, alongside the order summary.
3. Order list with the plugin's own order statuses plus shipping-method and tracking-number columns (HPOS-native).
4. Order edit screen with per-provider payment, shipping and e-invoice cards.
5. Issuing an e-invoice from the order screen, including carrier type and mobile barcode entry.

== Changelog ==

= 1.39.9 - 2026-12-25 =
Block checkout
* Fixed: the county field no longer shows a red error as soon as a customer switches from convenience store pickup to home delivery. An empty county still stops the order.
* Fixed: setup instructions written for the store are no longer shown to customers under a payment method that has no description of its own. If you want customers to see a text there, enter a description in the payment method settings.
* Fixed: if you changed the number of days customers have to pay by ECPay ATM, store code or barcode, the default description no longer shows the wrong deadline.

Checkout pages
* Fixed: if your main checkout page uses blocks and you also have a classic checkout page, the district field is no longer missing on the classic page.
* Fixed: if the checkout block is placed in the page template of your theme, customers who are not logged in can place orders again. Before, they were told to enter a valid city.

Refunds
* Fixed: when several refunds are made at almost the same time, the orders that need checking are now added to the list of refunds to check, sometimes a few minutes later. Before, some could be missing from the list, although the order notes were kept.

Shipping
* Fixed: PAYUNi shipping no longer writes a PHP warning when the cart needs no shipping or no shipping method is selected yet.
* Tested with simulated payments, not with real transactions.

= 1.39.8 - 2026-12-24 =
* Fixed: with WooCommerce Subscriptions, customers can now resubscribe using NewebPay recurring payments. Before, NewebPay recurring payments turned the resubscribe order away.
* Fixed: when a customer resubscribes, the payment result and saved card are now written only to the new subscription, not to the old one as well. Before, ending the old subscription could remove a card the new one was using, so its renewals might have failed.
* Changed: when a subscription is cancelled or expires, its saved card (PAYUNi, ECPay, LINE Pay, TapPay, Shopline Payments) is now removed from the payment provider about one day later instead of right away. If the customer has resubscribed and that order is still waiting for payment, or the payment method has been turned off since then, it waits another day, up to three times. The ended subscription is not charged during this time.
* Improved: if a saved card cannot be removed because of an error, a note is added to the subscription asking you to remove it in the payment provider's dashboard.
* Not covered: if, after the last extra day, the new order is still waiting for payment or the payment method is still turned off, the card is not removed automatically. The subscription gets a note, and you need to remove the card in the payment provider's dashboard. If the payment method was already turned off when the subscription was cancelled or expired, the card is not removed and no note is added, so please check the payment provider's dashboard yourself.
* Tested with simulated payments, not with real transactions.

= 1.39.7 - 2026-12-24 =
* Fixed: you are now also told about an earlier payment when that payment was only listed for you to check, such as a SmilePay card payment you confirmed yourself, a payment that could not be recorded after several retries, or a NewebPay, PayNow or Shopline payment received after you changed the order to processing.
* Fixed: when an ECPay saved card payment or renewal does not match the order total, the amount received is now recorded. If the order is then paid another way, you are told about the earlier payment.
* Fixed: the count behind the summary email for rejected notices is saved again if the database was busy, so the email is not sent one notice late.
* Fixed: when an order had already been paid once and a later payment could not be recorded on it, that payment disappeared from the admin notice of orders to check, and only the order note was left. An order with several such payments showed only the last one. Each payment now stays in the notice, with its transaction number, until it is recorded or you select "I have checked it". If you have orders that were recently refunded and then paid again, please check their order notes.
* Improved: the orders list uses fewer database queries, mostly on stores where HPOS is off or where only some ECPay payment methods are enabled.
* Tested with simulated notices, not with real transactions.

= 1.39.6 - 2026-12-24 =
Payments
* New: when an order is paid and an earlier payment on it has not been refunded, you are told right away by email, order note and admin notice, whichever services were used. Before, you were told only if the earlier payment's notice arrived again. If it is not clear whether the earlier payment was refunded, there is a note and an admin notice but no email. Test-mode payments are left out.
* New: the two SmilePay cases listed as not covered in 1.39.5 are now covered. A second payment after one that did not match the order total is reported by email, order note and admin notice. A second card authorized after the order is paid is only written in an order note, because SmilePay card results cannot be verified automatically.
* Changed: when the amount paid through SmilePay differs from the order total, the order is put on hold for you to check.
* Fixed: if the order total changed before a NewebPay first recurring payment, a LINE Pay payment confirmed later, or a payment recorded by a background retry, the order is now put on hold for you to check instead of being marked as paid.
* If your store has used NewebPay recurring payments, please check the first payment amounts and invoices. Some orders may have been marked as paid with a different amount.
* Fixed: the NewebPay mandate number is now saved when the first payment notice arrives before the mandate setup notice.
* If you refund only in the provider's dashboard, also add a manual refund to the order, or mark the order as checked in the admin notice.
* Not covered: orders paid before 1.39.5 usually have no record of the earlier payment, and a second payment without its own transaction number, such as cash on delivery or a bank transfer, looks like the same payment.
* Tested with simulated notices, not with real transactions.

E-invoices for subscription renewals
* Fixed: with WPSubscription, renewal invoices now use the company, donation or carrier details chosen at checkout, for every invoice service. Please check earlier renewals: PAYUNi and ECPay may have issued the invoice to a member carrier instead, and ezPay, SmilePay, Amego and PayNow may not have issued one.
* Changed: if the subscription only has invoice details saved by another plugin, PAYUNi is not asked to issue the renewal invoice, and an admin notice asks you to issue it on the order page. With WPSubscription, later renewals follow the type you choose there. With WooCommerce Subscriptions, issue each renewal's invoice on its order page.

Shipping
* Fixed: when NewebPay payments and NewebPay shipping are both enabled, a shipping notice for an order number not found on this site no longer causes a server error.

= 1.39.5 - 2026-12-24 =
Payments
* New: you are notified by email and order note, and in most cases by an admin notice, when a customer pays the same order twice. The first payment stays on the order, so refunds still go to it. For earlier orders, check your payment provider's dashboard.
* New: if a customer switches to another payment method but then pays on a page or with a payment code opened earlier, the order status is not changed and you are asked to check the payment.
* Fixed: LINE Pay is no longer asked to charge an order that is already paid, or whose total changed after the LINE Pay page was opened. The customer is told why. If LINE Pay does not clearly answer whether a payment was charged, it is not sent again and you are asked to check it.
* Fixed: after a refund, the customer's new payment is recorded as usual, and a repeated notice for the refunded payment no longer changes the order. If you refund only in the provider's dashboard, also create a refund in WooCommerce.
* Fixed: when a payment does not match the order total, or an order is on hold for you to check a payment, later notices no longer complete or change the order without telling you.
* Fixed: PChomePay refunds use the payment the customer completed, and NewebPay refunds, AFTEE capture and payment lookups use the payment that succeeded, not the last page opened.
* Fixed: with the WooCommerce "HPOS Data Caching" feature on, an order changed by another request, such as two payment notices arriving at the same time, is now read again from the database. This also covers refunds, invoices and shipments.
* Improved: a successful payment that could not be recorded on the order is retried automatically, and an admin notice tells you if it still fails.
* New: when payment or shipping notices repeatedly fail verification, or a paid order receives a failed or expired notice, you get one summary email, at most once a day for each service.
* Improved: TapPay refund notes show the transaction number, and SmilePay card installments show the number of installments.
* Not covered yet for SmilePay: a second payment after one that did not match the order total, and a second card authorized after the order is paid. Check these in the SmilePay dashboard.
* Second payments and payments after a refund were tested with simulated notices, not with real transactions.

E-invoices
* New: SmilePay e-invoices support allowances and voiding allowances. Refunds never send an allowance automatically; issue it under WooCommerce > Refunds to review. This was tested on the SmilePay test server, not on the live server, so please check your first allowance in the SmilePay dashboard.
* Changed: SmilePay invoices with a mobile barcode or Citizen Digital Certificate also send CarrierID2, which the SmilePay documentation lists as required. The certificate has not been tested.
* Fixed: ECPay, SmilePay, ezPay, Amego and PayNow invoices carry the full buyer address with the city in Chinese. PayNow can now deliver paper invoices that could not be delivered before; ask PayNow whether mailing costs extra.
* Fixed: when ECPay, Amego, ezPay or SmilePay does not clearly answer an allowance request, it waits for you to confirm, so it is not issued twice.
* Fixed: when PAYUNi issues the invoice together with the payment, other invoice services no longer issue a second one. If PAYUNi fails to issue it, or an order ends up with more than one valid invoice, an admin notice lists the order.
* Improved: voiding the invoice of a cancelled order is retried up to 5 times, then an admin notice shows the reason.
* Changed: when an order still has invoice details saved by RY Tools, woomp or the official ECPay plugin, its invoice is not issued automatically without them. An admin notice asks you to issue it.

Shipping
* Fixed: SmilePay T-Cat shipments send the full shipping address and the recipient's phone. Please check the address in the SmilePay dashboard for T-Cat parcels that have not shipped yet. A shipment is not created when the address is incomplete.
* Fixed: addresses sent to carriers always have the city in Chinese and write 台 instead of 臺 in city and district names.
* Fixed: orders with a deleted product no longer cause an error, and a deleted variation is no longer shipped at room temperature by mistake.
* Changed: new orders keep each product's temperature zone from checkout. Earlier orders follow the product's current setting.
* Improved: NewebPay shipping links an existing shipment to the order again, shows clear messages, and only applies updates to an order that uses NewebPay shipping.
* Fixed: the "order shipped" email no longer says the tracking number is below when there is none. Text you changed yourself is kept.
* Improved: when the browser blocks label tabs in bulk printing, a message says how many and how to allow them.

Checkout
* Fixed: on the block checkout, returning customers no longer have to choose their district again, changed addresses use the new district, and the postcode is also copied to the billing address.
* Changed: SmilePay test mode uses your own test credentials instead of a built-in account. If test mode is on and they are empty, SmilePay payment and shipping methods are hidden. Live settings are unchanged.
* Changed: SmilePay T-Cat cash on delivery is not offered when the order total is below NT$160.

Other
* Improved: how keys are stored, and fewer database queries, files and memory on pages that do not use this plugin.
* Changed: the saved SmilePay Mid is no longer shown on the settings page, and "Run the invoice step" also checks the invoice void or allowance permission.
* Changed: Tested with WooCommerce 11.4.

= 1.38.0 - 2026-12-21 =
* New: the "Shipped" email is sent once per order whenever the order becomes Shipped (carrier update, order screen, REST API or another system), and shipping emails can show the tracking number, carrier and tracking link for every carrier, including SF Express and Kerry TJ.
* Fixed: SmilePay and PAYUNi payment notices are only accepted for the payment the order actually sent; ECPay invoice void and allowance dates; TapPay card payments no longer send an unsupported field; test-mode payment results arriving twice are handled once.

= 1.37.2 - 2026-12-18 =
* Fixed: TapPay payment notifications (Backend Notify) were rejected with HTTP 401 in live mode. Notifications are now confirmed by looking up the transaction at TapPay, and the unused "webhook signing key" settings were removed.

= 1.37.1 - 2026-12-18 =
* Fixed: NewebPay shipping store selection, shipment creation, label printing and status queries failed with "encryption error" (4104); pickup-without-payment shipments now use the NewebPay payment's order number, as NewebPay requires.

= 1.37.0 - 2026-12-18 =
* Changed: The MCP endpoint is now shared by Moksa plugins at `/wp-json/moksa/v1/mcp`; the old address keeps working.
* New: Choose which order changes external AI may carry out over MCP, one by one and all off by default, with a one-time confirmation and an hourly limit per account counted in orders. The old preview-only option no longer applies, and "print shipping label" is now one of these choices.

= 1.36.1 - 2026-12-17 =
* Fixed: Stricter checks when confirming refunds, e-invoice voids and allowances, including from Moksa AI; allowances can no longer add up to more than the invoice.
* Changed: Bundled Moksa AI launcher updated.

= 1.36.0 - 2026-12-16 =
* New: SF Express (順豐速運) home delivery within Taiwan, off by default. Create, print and cancel waybills from the order page; delivery updates from SF Express update the order automatically. Its keys are stored encrypted.

= 1.35.3 - 2026-12-15 =
* Changed: Declared compatibility with WooCommerce 11.3 in the plugin header, matching the readme.
* Changed: Removed internal code that is no longer used.

= 1.35.2 - 2026-12-15 =
* Changed: Each page now loads only the parts of the plugin it needs, so pages that don't use payments, shipping or invoices load far less code and make one extra database query at most.
* Changed: LINE Pay settings are read only when a LINE Pay payment needs them; settings saved by older versions keep working as before.

= 1.35.1 - 2026-12-15 =
* Changed: Fewer database queries on every page. Settings that are read on most requests are loaded together in one query, and settings read many times in one request are remembered.
* New: Kerry TJ waybill numbers that timed out but were received by Kerry TJ can be registered to the order from the order page; numbers already issued are never issued again, even after the range is changed.

= 1.35.0 - 2026-12-15 =
* New: Kerry TJ (嘉里大榮) home delivery. Create, update and void waybills from the order page using your own waybill number range, print 10x10 or A4 labels and the shipment list (one order or many from the order list), and book ambient return pickups. A test-mode switch sends waybills to Kerry TJ's test system.
* New: Kerry TJ delivery status is checked every hour and can move the order to Shipped and then Completed (you choose the statuses in the settings); exceptions and returns are added as order notes.
* Changed: A completed cash-on-delivery order whose parcel is returned is no longer cancelled automatically; an order note is added instead. Applies to all shipping providers.

= 1.34.7 - 2026-12-14 =
* Fixed: PAYUNi T-Cat labels: printing no longer sends the label request a second time, the print and look-up buttons on the order page no longer save the whole order, and orders that already have a T-Cat number show "Download label" on both the order page and the order list.
* Fixed: PAYUNi shipping notices sent to a notify URL with an extra `/wc-api/` (for example `/wc-api/wc-api/payuni_shipping_tcat_notify`) are now accepted. The correct URLs are shown in the PAYUNi shipping settings.
* Fixed: A failed PAYUNi shipment look-up no longer clears the shipment number on the order, and T-Cat status notices without a number no longer clear the stored T-Cat number.

= 1.34.6 - 2026-12-12 =
* Changed: NewebPay notices are accepted only when their merchant ID matches the one in your settings (letter case does not matter). Make sure the merchant ID in the NewebPay settings is the same as in your NewebPay dashboard, or payment notices will be rejected and orders will stay pending.
* Changed: When an already paid NewebPay order receives a notice for the same transaction with a different amount, the order is no longer put on hold and its recorded paid amount is not overwritten; the notice is noted on the order and emailed to the site admin to check.
* Improved: A NewebPay order waiting for an ATM or convenience store payment is no longer marked failed by a failure notice for another transaction, a payment already recorded on a cancelled or refunded order is not processed again, and repeated notices that leave an order unchanged are noted only once.
* New: The `moksafowo_newebpay_accept_notification` filter lets a site add its own checks before a NewebPay notice changes an order.

= 1.34.5 - 2026-12-10 =
* Fixed: When TapPay does not reply to a card or wallet payment in time, the order is put on hold and the transaction is looked up at TapPay instead of failing, so customers are not asked to pay twice. Payment notices for an earlier attempt of the same order are matched too.
* Fixed: A payment is recorded only once when the payment notice and the customer's return arrive at the same time. ECPay, NewebPay and TapPay payments reported again for an already paid order are noted on the order and emailed to the site admin.
* Fixed: Shipping cost formulas that cannot be calculated are rejected when saved, and existing ones are listed in an admin notice instead of silently charging 0. Formulas only expand the [moksafowo_addfee] shortcode; other shortcodes in a formula now count as an error.
* Fixed: The "Pay for order" page offers payment methods based on that order's shipping method. ECPay and SmilePay e-invoices send the buyer's phone number as digits only.

= 1.34.4 - 2026-12-10 =
* Fixed: After moving to another host or changing the security keys in wp-config.php, saved PAYUNi and LINE Pay credentials that can no longer be decrypted are treated as empty. The payment and shipping methods that need them are hidden, and an admin notice lists them with a link to enter them again.
* Fixed: SmilePay callback addresses keep working after the security keys in wp-config.php change.

= 1.34.3 - 2026-12-05 =
* Fixed: An order can no longer get a second valid e-invoice when two invoice requests run at the same time or another service (including a previous plugin or an external system) has already issued one.
* Fixed: The order list, customer pages and emails now show the same invoice as the order page when an order has more than one valid invoice, and the order page warns about it.

= 1.34.2 - 2026-12-04 =
* Fixed: Taiwan address dropdowns no longer pick the first district when the customer changes the city or county on classic checkout and My Account. The customer has to choose a district, and the postcode follows it.
* Fixed: Checkout and My Account now check that the district belongs to the chosen city or county and that the postcode matches it, and ask the customer to correct it if not.

= 1.34.1 - 2026-12-02 =
* New: "Check out subscriptions on their own" option for WPSubscription stores using NewebPay recurring card payments. The cart can hold one subscription and nothing else, checked when adding to the cart and again at checkout.
* Fixed: When a subscription cart does not qualify for NewebPay recurring card payments and every other payment method is hidden by WPSubscription, checkout now explains why (mixed cart, shipping fee or discount) instead of only saying no payment methods are available.

= 1.34.0 - 2026-12-02 =
* New: NewebPay recurring card payments support a WPSubscription sign-up fee. The customer pays the fee and the first payment by card, then sets up the monthly charges on NewebPay, which start from the next billing date. Other cart fees still hide this payment method.

= 1.33.2 - 2026-12-02 =
* Fixed: Settings pages no longer flicker as they load. Every payment, shipping and e-invoice module with separate test and live credentials now shows which credentials are in use and only the set that is actually read, collapsed sections stay collapsed, and switched-off sections on the Advanced page are greyed out straight away.

= 1.33.1 - 2026-12-01 =
* Fixed: When a WordPress.org language pack is installed, checkout payment method labels use its wording first, and the bundled translation fills in only what the pack is missing.

= 1.33.0 - 2026-12-01 =
* New: The plugin ships its own Traditional Chinese (Taiwan) translation and uses it when your site has no language pack for this plugin from WordPress.org. When a WordPress.org language pack is installed, that one is used.
* Changed: Updated the shared settings layer, so a settings page still saves if its save request cannot be reached.

= 1.32.0 - 2026-12-01 =
* New: The settings pages save only the settings you changed, without reloading the page. Unsaved changes are counted, a value that is not accepted is marked on its field and nothing is saved, and if someone else saved the same setting after you opened the page you can choose whose value to keep. Saving still works with JavaScript turned off.
* Changed: A status color left empty is now reported instead of being skipped silently.
* Fixed: The settings page no longer flashes the plain WooCommerce layout before showing the cards, and its scripts load only on the pages that use them. The block editor no longer loads the PAYUNi payment script. Checking which payment methods are available outside the cart no longer logs a PHP warning.

= 1.31.0 - 2026-12-01 =
* New: Rename order statuses (WooCommerce and Moksa shipping statuses) under Advanced settings; only the name shown changes. Orders left in a "shipped" status by an earlier plugin stay visible and can be switched to Moksa statuses in bulk.
* New: A setting to turn off hiding the address fields for convenience store pickup.
* Fixed: In block checkout, switching from store pickup back to home delivery checks the address again; picking a store right after choosing store pickup no longer switches the shipping method back. Also fixes the Taiwan field order in block checkout.

= 1.30.0 - 2026-11-30 =
* New: Convenience store pickup no longer asks for an address. With any Moksa store pickup method, the classic and block checkout hide the address fields; saved customer addresses are kept.
* Fixed: Logged-in customers no longer lose their chosen shipping method and pickup store after picking a store on the ECPay, NewebPay or PAYUNi store map.

= 1.29.0 - 2026-11-29 =
* Changed: The plugin no longer reads or writes the tables used before 1.22. Customer-service messages and the order-number search index use WordPress data types only. See the FAQ on deleting the old tables.
* Fixed: The hourly shipping status check no longer runs twice an hour on some stores.

= 1.28.0 - 2026-11-26 =
* New: PAYUNi credit card payments can take the card details on the checkout page (embedded PAYUNi form), including the first payment of subscriptions. Off by default; PAYUNi must enable the embedded card form for your store first.
* Fixed: The AI assistant permission checks also work with WordPress 7.2.

= 1.27.1 - 2026-11-26 =
* Fixed: With PAYUNi returns turned on, the shipping details on the order page are shown again above the returns section.

= 1.27.0 - 2026-11-25 =
* New: PAYUNi returns. Create a 7-ELEVEN return code or book a T-Cat return pickup from the order page, check the return status, and optionally email the details to the customer. Return details are shown on the customer's order page. Off by default; PAYUNi must enable the back-end logistics API for your store first.
* Fixed: The AI assistant reports invalid action details as an input error instead of a permission error.

= 1.26.4 - 2026-11-25 =
* Fixed: PAYUNi return shipments (T-Cat returns and 7-ELEVEN return codes) no longer update the order's delivery status. Their status updates are added as order notes instead.
* Fixed: AI assistant actions that change data always ask for confirmation, and permissions are checked again before each action runs.

= 1.26.3 - 2026-11-25 =
* Fixed: Privacy: e-invoices (PayNow, ECPay, Amego, ezPay, SmilePay) only send the buyer's address when a paper or company invoice is issued. PayNow invoices also handle commas and line breaks in buyer details correctly.
* Fixed: Rejected PAYUNi payment notices are always logged as warnings, even with the debug log off.

= 1.26.2 - 2026-11-24 =
* Fixed: Stores that used the order lookup index or customer messages before 1.22 now finish moving that data to the new storage in the background; the move never started before.
* Fixed: The "add order note" ability is no longer exposed to MCP clients by default (for example through the MCP Adapter plugin), because it changes orders.

= 1.26.1 - 2026-11-24 =
* Fixed: Security: in test mode, ECPay and TapPay payments no longer mark orders as paid. They are put on hold with a note, and a warning shows in the admin while test mode is on.
* Fixed: Security hardening for TapPay notices without an amount, SmilePay card callbacks and PAYUNi shipping logs (no customer details are logged).

= 1.26.0 - 2026-11-20 =
* New: Moving from woomp: ECPay invoices issued by woomp are recognised, so no second invoice is issued for those orders, and they can be voided or given an allowance from the order page. woomp's Shipped and Out for delivery order statuses stay visible and can be switched to Moksa statuses in bulk.
* New: Orders whose invoice was issued by another system (for example an ERP) can be marked with the `_moksafowo_invoice_external` order field: no invoice is issued for them and refunds never void or credit that invoice.
* New: A tool under WooCommerce > Status > Tools converts Taiwan county names saved in Chinese in customer addresses to the dropdown values; it shows how many customers will change before you run it. Orders are not changed.
* New: Optional Phone column in the order list, and one-line Taiwan addresses on the order edit screen.

= 1.25.0 - 2026-11-19 =
* New: Customers can change the card on their ECPay or Shopline Payments subscriptions under My account. The new card is checked with a small authorisation that is cancelled right away, and the subscription switches only after the card is saved (at most 3 tries a day).
* New: PAYUNi LINE Pay, AFTEE, icash Pay and JKOPAY payments can now be refunded from the order page.
* Changed: TapPay card changes by customers are now off by default (they skip 3-D Secure); turn them on in the TapPay card settings.
* Fixed: LINE Pay refunds of payments that were authorised but not yet captured now cancel the authorisation or capture only the remaining amount.
* Fixed: Refunds whose result could not be confirmed are always listed under Refunds to review, including refunds made through the REST API.
* Fixed: ECPay card saving failed when the customer's name contained digits, and Shopline Payments trial subscriptions could be put on hold after the card was saved.

= 1.24.0 - 2026-11-19 =
* New: Refunds are guarded: confirm with the last 4 characters of the order number, double clicks and parallel refunds on one order are blocked, and refunds whose result could not be confirmed are listed under WooCommerce > Refunds to review.
* New: After a refund, the e-invoice is voided (full refund in the same filing period) or given an allowance (partial or later period); failures are retried, listed and emailed.
* Fixed: PAYUNi, ECPay and NewebPay card refunds now work while the payment is still waiting to be captured.
* Fixed: The MCP tool list no longer loads every ability on the site on each request.

== Upgrade Notice ==

= 1.39.9 =
Fixes for block checkout, classic checkout pages next to a block checkout, and the list of refunds to check. If a payment method has no description, block checkout no longer shows the setup instructions there.

= 1.39.8 =
Customers can resubscribe with NewebPay recurring payments. Saved cards of ended subscriptions are now removed about one day later instead of right away.

= 1.39.7 =
Tells you about earlier payments in more cases and keeps unrecorded payments in the admin notice. If you have orders that were recently refunded and then paid again, please check their order notes.

= 1.39.6 =
Tells you as soon as an order is paid while an earlier payment has not been refunded. If you use WPSubscription, please check the invoices of earlier renewals.

= 1.39.5 =
Tells you when an order is paid twice, and fixes payments after refunds and addresses on invoices and shipments. If SmilePay test mode is on, enter your own test credentials after updating.

= 1.38.0 =
Shipped email sent once per order with tracking details for every carrier, and stricter SmilePay and PAYUNi payment notices.

= 1.37.2 =
Fixes TapPay payment notifications being rejected (HTTP 401) in live mode.

= 1.37.1 =
Fixes NewebPay shipping (store map, shipments, labels and status queries returned error 4104).

= 1.37.0 =
Order changes over MCP are now chosen one by one and all start off; the MCP endpoint moves to /wp-json/moksa/v1/mcp (the old address still works).

= 1.36.1 =
Stricter checks when confirming refunds, e-invoice voids and allowances.

= 1.36.0 =
New optional SF Express home delivery module (off by default).

= 1.35.3 =
Housekeeping: WooCommerce 11.3 compatibility declared in the plugin header and unused code removed.

= 1.35.2 =
Lighter pages: each page loads only the parts of the plugin it needs.

= 1.35.1 =
Faster pages: far fewer database queries for this plugin's settings. Kerry TJ: register timed-out waybill numbers to the order.

= 1.35.0 =
Adds Kerry TJ (嘉里大榮) home delivery: waybills, labels, shipment lists, return pickups and delivery status. The module is off until you enable it.

= 1.34.7 =
Fixes PAYUNi T-Cat label printing and accepts shipping notices sent to a notify URL with an extra /wc-api/. Recommended for stores using PAYUNi shipping.

= 1.34.6 =
Stricter checks on NewebPay payment notices. Before updating, make sure the NewebPay merchant ID in your settings matches your NewebPay dashboard, or payment notices will be rejected.

= 1.34.5 =
Safer TapPay payments when the payment service is slow, no double-recorded payments, and shipping cost formulas that are checked instead of silently charging 0. Recommended for all stores.

= 1.34.4 =
Shows which saved credentials need to be entered again after a host move, instead of failing quietly. Recommended for all stores.

= 1.34.3 =
Stops an order from getting two valid e-invoices and warns about orders that already have more than one. Recommended for all stores that issue e-invoices.

= 1.34.2 =
Prevents orders from being placed with a district that does not belong to the chosen city or county. Recommended for all Taiwan stores.

= 1.34.1 =
Optionally check out WPSubscription subscriptions on their own, and see why NewebPay recurring payments are unavailable instead of an empty payment list.

= 1.34.0 =
NewebPay recurring card payments now work with WPSubscription sign-up fees.

= 1.33.2 =
Settings pages load without flickering and show only the test or live credentials in use.

= 1.33.1 =
Checkout labels follow the WordPress.org language pack first once one is available.

= 1.33.0 =
Admin screens show in Traditional Chinese on Taiwan sites even before a WordPress.org language pack is available.

= 1.32.0 =
Settings pages save only what you changed. Your current settings are kept as they are. An empty status color is now reported instead of being skipped.

= 1.30.0 =
Store pickup orders no longer need an address, and logged-in customers keep their pickup store after using the store map.

= 1.29.0 =
Stops using the tables from before 1.22. Upgrading from 1.21 or earlier? Update to 1.28 first and let it run for a day.

= 1.28.0 =
Adds an optional embedded PAYUNi card form on the checkout page, off by default.

= 1.27.1 =
Shows the PAYUNi shipping details on the order page again when returns are turned on.

= 1.27.0 =
Adds PAYUNi returns (7-ELEVEN return codes and T-Cat return pickups), off by default.

= 1.26.4 =
Return shipments sent through PAYUNi no longer change the order's delivery status.

= 1.26.3 =
Privacy update for e-invoices: the buyer's address is only sent when a paper or company invoice is issued.

= 1.26.2 =
Finishes moving older order lookup and customer message data to the new storage, and stops exposing the "add order note" ability to MCP clients by default.

= 1.26.1 =
Security fix. If ECPay or TapPay is still in test mode on a live store, turn it off: test-mode payments are now put on hold instead of being marked as paid.

= 1.26.0 =
Adds a migration path from woomp (invoices, order statuses and Taiwan county names). Nothing changes for existing data until you use the new tools.

= 1.25.0 =
If you use ECPay saved cards, make sure the card check amount in the ECPay settings is at least the minimum transaction amount in your ECPay contract, otherwise saving cards fails. TapPay customer card changes are now off until you turn them on.

= 1.24.0 =
Refunds from the order page now ask for the last 4 characters of the order number. E-invoices follow refunds automatically only if your invoice settings already void automatically; otherwise they are listed under WooCommerce > Refunds to review.

= 1.23.0 =
Stores already using PAYUNi shipping keep creating shipments the way they do now. You can switch to creating them on the PAYUNi payment page under PAYUNi shipping settings.

= 1.22.0 =
Customer-service messages and the order-number search index move to WordPress data types in the background after you update. Nothing to do; the old tables are kept so you can roll back.
