=== Moksa for WooCommerce ===
Contributors: moksa0923
Tags: woocommerce, taiwan, payment, shipping, invoice
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.40.6
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Requires Plugins: woocommerce
WC requires at least: 9.9
WC tested up to: 11.4

A Taiwan e-commerce toolkit for WooCommerce. Bundles Taiwanese payment, shipping and e-invoice integrations.

== Description ==

A Taiwan-focused WooCommerce extension. Toggleable modules cover ECPay (綠界), NewebPay (藍新), SmilePay (速買配), LINE Pay, PAYUNi (統一金流), PayNow (立吉富), PChomePay (支付連), TapPay and Shopline Payments for payments; ECPay, SmilePay and PAYUNi for convenience-store pickup and home delivery, NewebPay for convenience-store pickup only, and Kerry TJ (嘉里大榮) and SF Express (順豐) for home delivery only; ezPay, ECPay, SmilePay, PayNow and AMEGO for Taiwan e-invoicing.

Enable only the providers you need from a single settings page — payment, shipping and invoice modules are fully independent and can be mixed in any combination.

HPOS-native, Block Checkout-native, PHP 8.2+ strict-typed, GPLv3, no premium gating.

= Moksa AI assistant =

Built on the WordPress 7.0 AI Client, Moksa AI is an optional in-admin chat assistant that lets you run common store tasks in natural language: find orders by invoice / shipping / payment number, look up order details and counts, change order status (single or batch), add order notes, issue / void / allowance e-invoices (where the provider supports it), create and print shipping labels, and enable or disable modules, individual payment methods and invoice issuing methods. For shipping methods it finds the right one and gives you the link to switch it on or off. Every action that changes data first shows a summary and waits for your explicit confirmation before it runs. The assistant uses whichever AI provider you connect under Settings → Connectors — the plugin never handles your AI keys, refunds, or credentials.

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
* **NewebPay Logistics (藍新物流)** — CVS only. Endpoints: core.newebpay.com (test mode: ccore.newebpay.com). Terms: https://www.newebpay.com/website/Page/content/new_service_policy — Privacy: https://www.newebpay.com/website/Page/content/privacy
* **PAYUNi Logistics (統一物流)** — 7-11 / home delivery (incl. cold chain). Endpoints: api.payuni.com.tw (test mode: sandbox-api.payuni.com.tw). Terms: https://www.payuni.com.tw/terms — Privacy: https://www.payuni.com.tw/privacy
* **PAYUNi Logistics returns (統一物流退貨)** — optional, off by default. Same endpoints and policies as above. When you create a 7-ELEVEN return code from the order page, the customer's name, the value of the goods, the return fee and (if linked) the original shipment number are sent to PAYUNi. When you book a T-Cat return pickup, the customer's name, mobile number and pickup address, the item description, temperature, parcel size, pickup date and time window, your note for the driver, the original shipment number (if any) and your store's name, phone and address are sent to PAYUNi. Nothing is sent until you click the button on the order page.
* **Kerry TJ Logistics (嘉里大榮物流)** — home delivery, optional, off by default. When you create, update or print a waybill or a shipment list, or book a return pickup from the order page or the order list, the recipient's name, phone, postcode and address, the number of pieces, ship date, temperature, your note, the order number, the cash-on-delivery amount (pay on delivery only) and your store's customer number, name, phone and address are sent to Kerry TJ. To look up delivery status (once an hour, and when you click "Check delivery status now"), only the waybill numbers are sent. Nothing is sent until you click a button, except the hourly status look-up, which you can turn off. Endpoints: api.kerrytj.com (waybills, labels, return pickups; test mode uses the /EDIEntranceTest path on the same hostname) and KerryTracingEDI.kerrytj.com (delivery status). Terms: https://www.kerrytj.com/zh/leagal.html — Privacy: https://www.kerrytj.com/zh/privacy.html
* **SF Express (順豐速運)** — home delivery within Taiwan, optional, off by default. Nothing is sent until you click a button on the order page. Creating a waybill sends the recipient's name, phone and address, your note, a reference made from the order number, the cash-on-delivery and insured amounts, and your store's SF Express account and sender details; other actions send only the waybill number or that reference, and status checks also send the last 4 digits of the recipient's phone. Your App Key and App Secret are first exchanged for an access token. Delivery updates that SF Express pushes to your store are accepted only with a valid signature. Endpoints: api-ifsp.sf.global (test: api-ifsp-sit.sf.global); labels are downloaded from the address SF Express returns. Terms: https://htm.sf-express.com/tw/tc/Customer_Zone/shipment_waybill_contract_terms/taiwan_send/ — Privacy: https://htm.sf-express.com/tw/tc/use_clause/privacy_policy.html
* **SmilePay Logistics (速買配物流)** — 7-11 / FamilyMart / home delivery. Endpoints: ssl.smse.com.tw (SmilePay's own API hostname; see the SmilePay entry above — same operator as smilepay.net; test mode uses the /api_test path on the same hostname). Terms: https://www.smilepay.net/em/servicepolicy.asp — Privacy: https://www.smilepay.net/em/servicepolicy.asp (single combined service & personal-data-protection document)

= E-invoice (Taiwan electronic invoicing) =

These run when an invoice is issued for an order (immediately on payment, on completion, or manually, per your setting) and when you void / issue an allowance / query an invoice, where the provider supports it. Data includes the order amount, item descriptions and the buyer's carrier number, donation code or company tax ID entered at checkout.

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

= 1.40.6 - 2027-01-02 =
* Refunds: when a refund from the WooCommerce mobile app, the REST API or the ECPay card panel lost its connection to the payment provider, nothing was recorded, so refunding again could refund the customer twice. It is now listed under WooCommerce > Refunds to review and blocks further refunds until you check it. A refund in the ECPay card panel that is sent twice now runs once.
* Payments: a failed, expired or code-issued notice from an earlier payment attempt, or one that arrives after the order was cancelled or refunded, no longer changes the order. This affects all payment providers except LINE Pay.
* Subscriptions: a renewal charge that is interrupted or runs twice at the same time no longer charges the customer twice. If NewebPay charged a renewal but the renewal order could not be created, the subscription now shows a note.
* Shipping: a shipment is no longer created twice when the connection times out or the button is pressed twice. Repeated or late tracking notices no longer move an order backwards or send the "arrived at store" email again. SmilePay orders with several parcels are completed only after the last parcel is delivered.
* Invoices: when an invoice request times out, the result is looked up first, so no second invoice is issued. A retry no longer voids an invoice that was issued later. Invoice lines now add up correctly after partial refunds and on tax ID invoices, for all five services. The same manual allowance sent twice is issued once.
* Invoices: an Amego invoice issued between midnight and 8 a.m. on the first day of a tax period is no longer treated as belonging to the previous period.

= 1.40.5 - 2027-01-02 =
* Fixed: when the customer pays at the convenience store through PChomePay or the PAYUNi payment page, the whole order amount is collected there. If another parcel of the same order went by Kerry TJ, Kerry TJ was also asked to collect the full amount. It now collects nothing for these orders.
* Please check: for such orders with a Kerry TJ parcel you have not handed over yet, check the amount on the existing waybill.
* Fixed: when a refund issues an e-invoice allowance, the allowance now names the refunded items instead of always the first item of the order. This affects ECPay, ezPay, Amego and SmilePay invoices.

= 1.40.4 - 2027-01-02 =
* Fixed: when a cash on delivery order used two shipping methods, such as store pickup for one parcel and home delivery for the other, each carrier was asked to collect the full order total, so the customer could be charged twice. Each parcel now collects only its own items and shipping cost, and the parcels together collect the order total. This affects ECPay, NewebPay, PAYUNi, SmilePay, Kerry TJ and SF Express.
* Changed: if the amount for each parcel cannot be worked out, for example for orders placed before this update, orders with items added in the admin, or two different methods from the same carrier, the shipment is not created and a message shows the total to collect, so you can create it in the carrier dashboard.
* Please check: for cash on delivery orders with two shipping methods that you have not handed over yet, check the amount each existing shipment collects.
* Changed: at checkout, whether cash on delivery is offered now depends on the amount of each parcel.
* Fixed: PAYUNi status 56 means an uncollected parcel is still on its way back to you by home delivery. The order is no longer cancelled and the stock is no longer added back at that point; a note asks you to cancel the order once you have the parcel.
* Fixed: ECPay shipping in test mode said no credentials were set when the test credential fields were left empty. It now uses the public ECPay test account.

= 1.40.3 - 2027-01-01 =
* Fixed: PAYUNi, ECPay and NewebPay. When the carrier reported a delivery problem, such as a blocked road, a failed delivery attempt or a lost parcel, a shipped order was changed to Failed, its stock was added back and the failed order email was sent. The order status and stock now stay as they are, and the order gets a note asking you to check with the carrier. If the parcel then reaches the store or is collected, the order moves on as usual.
* Please check: orders that were already changed to Failed this way are not corrected by this update. Look for failed orders with a shipping status note and change them back to Shipped. Leave the product stock as it is: WooCommerce deducts it again when the order is completed.

= 1.40.2 - 2027-01-01 =
* Fixed: when an order was split into two parcels and store pickup was not the first one, the checkout did not show the button to choose a pickup store, so the order could not be placed. This affected ECPay, NewebPay, PAYUNi and SmilePay, in both the block and the classic checkout.
* Fixed: the SmilePay shipment for such an order can now be created when another shipping method comes first.
* Fixed: NewebPay store pickup in the block checkout on iPhone. The store button and the chosen store disappeared after the page was reloaded or after choosing a store.

= 1.40.1 - 2026-12-31 =
* Fixed: pay-on-pickup orders that were already on "Not collected" before this update are no longer cancelled automatically. If you had added the stock back to the product yourself, the stock would have been counted twice. The order now gets one note when the parcel is back with you, and you change its status yourself. This also applies to orders that reached "Not collected" while you were using 1.40.0.
* If you already added the stock back yourself, check the stock after you change such an order to Cancelled, because WooCommerce adds it back again.
* Orders that reach "Not collected" after this update work as before and follow the "Uncollected parcels" setting.

= 1.40.0 - 2026-12-31 =
Shipping
* New setting: Uncollected parcels (Advanced settings, Custom order statuses). When it is on, an unpaid pay-on-pickup order is cancelled and its stock restored once the uncollected parcel is back with you. When it is off, the order stays on "Not collected" until you change it. It is on by default, as before.
* Fixed: PAYUNi, NewebPay and SmilePay. The order is now also cancelled when you collect the returned parcel at the store. Before, this only worked for some status codes.
* Fixed: NewebPay. An order whose parcel is on its way back is now set to "Not collected".
* Improved: the hourly status check (ECPay and PAYUNi) now also looks up orders that are on "Not collected".
* Fixed: PAYUNi store pickup. An order split into one store pickup parcel and one home delivery parcel could not be placed in block checkout. If the home delivery parcel came first, the chosen store was not saved on the order.

Payments
* Fixed: LINE Pay no longer causes a fatal error when the channel secret is empty.
* Improved: PChomePay credit card can be used from NT$1. Instalments are offered from NT$30.
* Fixed: PChomePay notices that are sent again no longer add the same order note twice.

E-invoices
* Fixed: ECPay. An order with a total of 0 is no longer sent to be invoiced.
* Fixed: PAYUNi subscription renewals. If the customer chose a company invoice or a donation for the first payment, the renewal is no longer invoiced to a member carrier. You are asked to issue that invoice yourself.
* Fixed: lists of orders to check no longer lose an entry when two updates happen at the same moment.

Other
* SmilePay: the new verification code in its notices is compared and logged only. It does not affect orders.

* Tested with simulated payments and shipping notices, not with real transactions.

= 1.39.11 - 2026-12-27 =
Payments
* Fixed: ECPay on-site card payments and saved cards. If a payment did not match the order total, the order was put on hold, and the customer then paid again, a refund from the order page went to the second payment instead of the first. The order now keeps the first payment, and you are always told when a second one was received.
* Please check: orders paid this way that have an order note about an ECPay amount not matching the order total, followed by a refund or another payment. Search the order in the ECPay dashboard, see which payment was refunded, and correct it there if needed. This update does not change existing orders.
* Fixed: NewebPay, PayNow and Shopline Payments. If an order only had an unpaid payment code or a failed payment, you marked it as paid yourself and the customer paid afterwards, it is no longer reported as a possible double charge. The order records the payment actually received, and you are told if the amount differs from the order total.
* Fixed: LINE Pay. If the customer has not approved the payment yet, the order is no longer put on hold and can be paid again. If confirming a payment in the admin fails and LINE Pay reports no charge, the next payment is no longer blocked.
* Fixed: TapPay device wallets no longer replace the TapPay number of an order that another payment already paid.
* Fixed: SmilePay orders held for checking now record the amount received.

Changed in earlier versions, not mentioned then
* LINE Pay: a payment found to be completed is recorded with the amount sent for confirmation. If you authorize first and capture later, the order is put on hold for you to check.
* A failed order is marked as paid when its payment is found later and the amount matches.
* E-invoices: Amego and PayNow get no address if the street is empty. For ezPay and SmilePay, an address without a country is treated as Taiwan.
* The shipped email shows your contact address when there is no tracking number.

* Tested with simulated payments, not with real transactions.

= Older versions =
The changelog of earlier versions is in https://plugins.svn.wordpress.org/moksa-for-woocommerce/tags/1.39.11/readme.txt

== Upgrade Notice ==

= 1.40.6 =
Prevents double refunds, renewal charges, shipments and invoices when a connection times out or a request is sent twice, and stops old payment or tracking notices from changing orders. Recommended for all stores.

= 1.40.5 =
Kerry TJ no longer collects the order amount again when the customer already pays at the convenience store through PChomePay or PAYUNi. Check existing waybills of such orders that you have not handed over yet.

= 1.40.4 =
Cash on delivery orders with two shipping methods no longer ask each carrier to collect the full order total. Check the amounts on existing shipments of such orders that you have not handed over yet.

= 1.40.3 =
Shipped orders are no longer changed to Failed, and their stock is no longer added back, when PAYUNi, ECPay or NewebPay reports a delivery problem. Orders already changed this way need to be corrected by hand.

= 1.40.2 =
Fixes the missing "choose a pickup store" button at checkout when an order is split into two parcels and store pickup is not the first one.

= 1.40.1 =
Pay-on-pickup orders already on "Not collected" before this update are no longer cancelled automatically, so stock you added back yourself is not counted twice. Please change those orders yourself and check the stock.

= 1.40.0 =
New setting for uncollected parcels, on by default: unpaid pay-on-pickup orders are cancelled once the parcel is back with you, now also for PAYUNi, NewebPay and SmilePay. Turn it off if you prefer to change these orders yourself.

= 1.39.11 =
If you use ECPay on-site card payments or saved cards: a refund could go to the wrong payment when a customer paid again while the order was on hold. Please update, and see the changelog for which orders to check.

= 1.39.10 =
Fixes block checkout: iPhone and Safari customers could be unable to place a home delivery order, and the button to choose a pickup store could stay missing. Please update if you use store pickup.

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
