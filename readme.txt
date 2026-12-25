=== Verity ===
Contributors: askverity
Tags: woocommerce, site search, analytics, pixel, chat
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds the Verity Pixel, site search and website chat to your WordPress or WooCommerce store, without pasting code.

== Description ==

The Verity plugin adds the Verity tags to every page of your store:

* **Pixel**: measures visits and events on your store, after your visitor's consent.
* **Site search**: replaces your theme's search with Verity site search, with prices and add to cart on WooCommerce. [About Verity site search](https://ask-verity.com/products/site-search).
* **Website chat**: shows the Verity chat on your store.
* **Server-side conversions** (WooCommerce): orders carry the visitor's consent and click data, so Verity can send them to Meta, Pinterest and GA4. [About server-side tracking with Verity](https://ask-verity.com/products/server-side-tracking).
* **Shop events** (WooCommerce): product views, add to carts, removals, checkout starts and purchases with their products go to the Pixel, which passes them to the Meta pixel and the Pinterest Tag after marketing consent. Works with classic and block themes, the mini cart and the cart block, without Google Tag Manager or theme code.

You enter your site key from Verity under **Settings → Verity** and switch on the features you use. The Pixel, site search, website chat, "Send orders server-side" and "Identify shoppers by e-mail" are off by default, and no script loads on your store until you enter a site key and switch on the Pixel, site search or website chat. Two switches are on by default so that a WooCommerce store gets them as soon as the Pixel is on: "Send shop events", which does nothing while the Pixel is off, and "Cart recovery link", which only answers a `?vrt_cart=` link (see the questions below).

The plugin works on WooCommerce stores and on WordPress sites without WooCommerce. It adds no database tables, no scheduled tasks and no REST routes, and it makes no requests from your server. The tags it prints are the same for every visitor, so full-page caching stays safe. The exceptions: with server-side conversions and "Send the customer ID to Meta" on, a logged-in customer's Pixel tag carries their customer id for Meta (page caches do not serve pages to logged-in users); and with shop events on, a page that carries one visitor's events (the checkout, the order-received page, the first page after a cart change, and with identify on the first page of a logged-in customer's session) is sent with `Cache-Control: no-store` and marked for page caches not to store it. The cart recovery link (`?vrt_cart=`) is answered by your store with a redirect to the cart page and is also never cached; if your host or CDN caches pages regardless of query strings, exclude the `vrt_cart` query argument from its page cache, otherwise the link only shows the cached page and does not refill the cart.

A Verity account is required. [How Verity works with WooCommerce](https://ask-verity.com/integrations/woocommerce).

== Installation ==

1. Install and activate the plugin from **Plugins → Add New**, or upload the zip under **Plugins → Add New → Upload Plugin**.
2. Go to **Settings → Verity**.
3. Paste the site key from your Pixel or site search settings in Verity.
4. Switch on the Pixel, site search and website chat as needed, and copy the consent settings from your Pixel settings in Verity.
5. If you pasted a Verity snippet into your theme or a header and footer plugin before, remove it: the plugin adds the same tags.

== Frequently Asked Questions ==

= Does the plugin send data from my server? =

No. The plugin only prints script tags into your pages. The tags are loaded by your visitors' browsers, from Verity, as described under External services. On a WooCommerce store with the Pixel on, your store also answers one request from the visitor's own browser: after consent, the Pixel asks your store to set the Verity visitor cookie (see the next question). That request goes from the browser to your store, never from your server to Verity.

= Why does my store set the Verity visitor cookie? =

On a WooCommerce store with the Pixel on, the Pixel asks your store (`/?wc-ajax=vrt_visitor`) to set the visitor cookie `_vrt_id` after the visitor's consent, and your store sets it in its answer. Safari deletes a cookie written by a script after 7 to 30 days without a visit, and after 24 hours on a page reached from an ad click; a cookie your store sets lasts, so a returning visitor is recognised. The cookie holds only the random visitor id the Pixel already used, is readable by the Pixel (so it is deleted again when consent is withdrawn), and is set only in that answer, which is never cached and writes nothing to your database. There is no switch: it follows the Pixel.

= Do I need WooCommerce? =

No. Without WooCommerce the Pixel, site search and chat still work; site search then shows results without add to cart.

= I already pasted the Verity snippet. What now? =

Remove the pasted snippet when you install the plugin. Two copies of the same tag do not load twice, but a pasted snippet with other settings can win over the plugin's.

= What does "Send orders server-side" do? =

It is off by default. When you switch it on, the Pixel keeps the visitor's consent choice and ad click ids in a first-party cookie (`__Host-vrt_oc`), and at checkout the plugin copies the valid values onto the order as hidden order fields (`_vrt_*`). Verity reads them with the order and sends the purchase to the Meta, Pinterest and GA4 destinations you set up in Verity. The order-received page also tells the Pixel about the purchase, so the browser and server events count as one. The plugin itself still makes no requests from your server.

= What does "Send shop events" do? =

It is on by default and works while the Pixel is on. On a WooCommerce store the plugin tells the Pixel about product views (`view_item`), add to carts and removals (`add_to_cart`, `remove_from_cart`), checkout starts (`begin_checkout`) and purchases (`purchase`, with the ordered products). Cart changes are picked up on your server from WooCommerce itself, so every add to cart button counts once, and handed to the Pixel with the visitor's next page or cart update. After a cart change the next response also carries the whole cart: per product the ID, quantity, name, price, product page URL and image URL, plus the item count, total, currency and a cart recovery link. The Pixel receives it for the abandoned cart reminder in Verity. The cart and checkout pages always carry the current cart, and after a logout the next page reports an empty cart. The Pixel passes the events to the Meta pixel and the Pinterest Tag after marketing consent. With it on, events that Google Tag Manager or a Google plugin puts in the data layer are not counted a second time. Under **Product ID in shop events** pick the same product IDs as on your Meta and Pinterest destinations in Verity.

= What does "Cart recovery link" do? =

It is on by default, in the same shop events settings. The cart the plugin sends to the Pixel then holds a link to your home page with a `vrt_cart` query argument. It lists only product IDs, quantities and the attribute values a shopper picked (no prices, no personal data) and is not signed. When someone opens it, the plugin checks every line (published, can be bought, in stock, valid attributes), caps the quantity at the stock, adds only what is missing from the visitor's own cart, never lowers a quantity, and redirects to the cart page. A link that is not valid just lands on the cart page. The link needs only this switch and WooCommerce; it keeps working when shop events are switched off, but only while this switch is on will new carts carry it. Switched off, the abandoned cart reminder links to your home page. If your host or CDN caches pages, exclude the `vrt_cart` query argument from the page cache.

= What does "Identify shoppers by e-mail" do? =

It is off by default, in the same shop events settings, and works only with "Send shop events" and the Pixel on. When you switch it on, the Pixel learns a shopper's e-mail address, so the abandoned cart reminder in Verity can reach them: the address of a logged-in customer, on the first page of their session and after they log in, and the address a shopper types in the checkout e-mail field (classic and block checkout), when they leave the field. The address is not checked: anyone can type any address, so a reminder can reach an address its owner did not enter in your store. Its content always comes from your store, never from the browser. The Pixel sends the address to Verity only after consent and never to the Meta pixel or the Pinterest Tag. Mention it in your privacy policy.

= Where do I find my site key? =

In Verity, in your Pixel settings or your site search settings. It starts with `pxs_`.

== External services ==

This plugin connects your store to Verity, a third-party service. The plugin itself makes no server-side requests. It prints script tags into your store's pages; your visitors' browsers then load them from the hosts below. Nothing loads until you enter a site key under Settings → Verity and switch a feature on, and each feature can be switched off at any time.

* **Verity Pixel** (`px.vrtdg.com`), only when the Pixel is switched on: the browser loads the Pixel script `v1.js`, the on-site messages script that `v1.js` loads, when a vendor tag is set, the vendor tag script `vt1.js`, and, with shop events on a WooCommerce store, the shop events script `wc1.js`; it sends events to the Pixel's event endpoint on the same host. It sends a visitor id (stored in the visitor's browser once the consent purpose allows it; on a WooCommerce store your own store sets that cookie, `_vrt_id`, at the Pixel's request), the page URL, the events on the page (such as page views) and the visitor's consent state.
* **Verity site search** (`search.vrtdg.com`), only when site search is switched on: the browser loads the search scripts `s1.js`, `sw1.js` and `wm1.js`. It sends the visitor's search queries and the site key.
* **Verity website chat** (`chat.vrtdg.com`), only when website chat is switched on: the browser loads the chat script `c1.js`. It sends the visitor's chat messages and the site key.
* **Vendor tags loaded by the Pixel**, only when the Pixel is switched on, an id is entered for that vendor, and the visitor has given marketing consent: the Pinterest Tag (Pinterest; loads `s.pinimg.com/ct/core.js`, which sends to Pinterest) and the Meta Pixel (Meta; loads a copy of Meta's `fbevents.js` from the Pixel's own address, which sends to Meta). Each receives the page URL and the events on the page, under that vendor's own terms: [Pinterest terms](https://policy.pinterest.com/terms-of-service), [Pinterest privacy policy](https://policy.pinterest.com/privacy-policy), [Meta terms](https://www.facebook.com/legal/terms), [Meta privacy policy](https://www.facebook.com/privacy/policy).
* **Server-side conversions** (Verity), only when "Send orders server-side" is switched on, on a WooCommerce store: the plugin makes no request itself. At checkout it copies the visitor's consent choice, Verity visitor id and ad click ids (Meta, Google, Microsoft, TikTok and Pinterest click ids, and the GA4 client and session id when analytics consent was given) from the Pixel's first-party cookie onto the order. Verity reads them with the order through the WooCommerce REST API key or webhook you set up in Verity, and sends the purchase to the Meta Conversions API, the Pinterest Conversions API and GA4 when you connect those destinations in Verity, under each vendor's terms linked above. The order-received page passes the order id, total and currency to the Pixel. Only when "Send the customer ID to Meta" is also switched on (off by default), the Pixel tag of a logged-in customer carries their customer id, which the Meta Pixel sends to Meta, hashed, after marketing consent.
* **Shop events** (Verity Pixel), only when "Send shop events" and the Pixel are switched on, on a WooCommerce store: the plugin makes no request itself. It hands the events to the Pixel in your own pages and in WooCommerce's own cart responses: product ids (and the SKU or Facebook plugin id you chose for the ad tags), product names, prices, quantities, product page and image URLs, the currency and, for a purchase, the order id and total. After a cart change the whole cart also goes to the Pixel; with the cart recovery link on it carries a recovery link (`?vrt_cart=`) that holds only product ids, quantities and chosen attribute values. No name, e-mail address, address or customer id, unless "Identify shoppers by e-mail" is on (below). Cart changes wait in the visitor's own WooCommerce session for at most 5 minutes until their next response; nothing per visitor is put in a page a cache can store. After a logout the plugin sets the cookie `verity_cart_reset` (value `1`, no personal data, 5 minutes) so the next page reports an empty cart. The Pixel sends the events to Verity and, after marketing consent, to the Meta Pixel and the Pinterest Tag, as described above.
* **Identify shoppers by e-mail** (Verity Pixel), only when that switch, "Send shop events" and the Pixel are on, on a WooCommerce store: the plugin makes no request itself. For a logged-in customer it prints their account e-mail address into the first page of their session and the first page after a login, a page sent with `Cache-Control: no-store`; the Pixel reads the address a shopper types in the checkout e-mail field. After a login the plugin sets the cookie `verity_identify` (value `1`, no personal data, 5 minutes). The Pixel sends the address to Verity after consent, for the abandoned cart reminder, and never to the Meta Pixel or the Pinterest Tag.
* **Google Analytics 4 measurement id**: the Pixel loads no Google script. With an id entered and analytics consent given, it reads the visitor's GA4 session cookie for that stream so Verity can attribute orders to the GA4 session.
* **Verity's test hosts**, only when the constant `VERITY_STOREFRONT_ALLOW_STAGING` is defined in `wp-config.php` (for Verity's own testing; a store never needs it): the environment setting then also offers `px-staging.vrtdg.com`, `search-staging.vrtdg.com`, `chat-staging.vrtdg.com`, `px-dev.vrtdg.com` and `search-dev.vrtdg.com`, which serve the same scripts and receive the same data as the hosts above.

Every Verity service above (Pixel, site search, website chat, server-side conversions, shop events, identify and the test hosts) is provided under Verity's [terms of service](https://ask-verity.com/terms) and [privacy policy](https://ask-verity.com/privacy).

== Privacy ==

With "Send orders server-side" on, each order holds the buyer's consent choice, Verity visitor id and ad click ids as hidden order fields (`_vrt_*`). Click ids are personal data. They are only stored when the buyer gave marketing consent (the GA4 ids only with analytics consent), a refusal stores no click id, and a cookie older than 24 hours is ignored. The fields are included in WordPress's personal data export (Tools > Export Personal Data) and removed by its personal data erasure (Tools > Erase Personal Data), also after the switch is turned off. These tools reach only the copy on your store: the data Verity already received with an order is not erased by them, so forward an erasure request to Verity as well. Deleting the plugin removes its settings and these order fields from every order. Add the `__Host-vrt_oc` cookie and these order fields to your privacy policy.

With shop events on, the plugin sets one cookie of its own, `verity_cart_reset`, when a customer logs out. Its value is `1`, it holds no personal data, it is HttpOnly (and Secure on https) and lasts 5 minutes. Add it to your privacy policy too. A cart recovery link holds no personal data either: only product ids, quantities and chosen attribute values.

With the Pixel on, a WooCommerce store sets the Pixel's visitor cookie `_vrt_id` itself, after consent: a random id, readable by the Pixel (not HttpOnly), Secure on https, 400 days. It is the same cookie the Pixel sets on other sites, so the declaration in your consent manager stays as it is.

With "Identify shoppers by e-mail" on, the Pixel sends a shopper's e-mail address to Verity (a logged-in customer's account address, and the address typed in the checkout e-mail field) after consent, and the plugin sets the cookie `verity_identify` after a login (value `1`, no personal data, HttpOnly, Secure on https, 5 minutes). The address is personal data and is not verified. Add both to your privacy policy.

Verity's terms of service: https://ask-verity.com/terms
Verity's privacy policy: https://ask-verity.com/privacy

== Changelog ==

= 0.5.1 =
* A purchase now counts once when the order confirmation page loads again (a refresh, or the return from a banking app in a second window). Before, such a reload could record the order again from your site's own data layer.
* With "Send shop events" off and "Send orders server-side" on, the purchase on the order confirmation page is no longer also counted from your site's data layer; the other shop events stay as they were.

= 0.5.0 =
* Meta's browser cookies (`_fbp`, `_fbc`) in the newer format, with an extra part at the end, now reach Meta with your orders unchanged. Before, orders from shoppers with such a cookie went to Meta without it, so Meta matched fewer of them.
* New: "Run next to another Meta pixel", on by default. The Pixel then loads its own copy of Meta's script and works next to any other Meta pixel on your site. Use the same choice as on your Meta destination.
* New: "Send the customer ID to Meta", off by default. A logged-in customer's ID now goes to Meta only when you turn this on; use the same choice as for your Meta destination, under Customer data.
* Orders keep the session ids of up to four Google Analytics properties instead of one.

= 0.4.0 =
* Every product in the shop events (view, add to cart, remove from cart, checkout and purchase) now carries its category path, for example "Men > Jackets": the product's deepest category, at most 128 characters. Journeys can react to a category.
* For code experiments: when the Pixel is on, a small inline script in the page head briefly hides only the elements a running experiment changes for this visitor, so the original never flashes before the variant. It is the same for every visitor and never prints on checkout, payment and My account pages or for signed-in users who can edit posts.

= 0.3.0 =
* Tested up to WordPress 7.2.
* New: "Identify shoppers by e-mail", off by default. With it on, the Pixel learns the e-mail address of a logged-in customer and the address typed in the checkout e-mail field, after consent, so the abandoned cart reminder can reach the shopper. The address is not verified and never goes to the Meta pixel or the Pinterest Tag.
* The Pixel tag now marks checkout, payment and My account pages, and the pages of signed-in users who can edit posts, so custom code you add in Verity never runs there.

= 0.2.1 =
* The description now says which switches are on by default and which are off.

= 0.2.0 =
* Shop events now also send the whole cart to the Pixel after every cart change, for the abandoned cart reminder: product ids, quantities, names, prices, product and image URLs, the total and the currency. The cart and checkout pages always carry the current cart; after a logout the next page reports an empty cart (cookie `verity_cart_reset`).
* New: the cart recovery link (`?vrt_cart=`), with its own switch "Cart recovery link", on by default. It refills a shopper's cart on any device: every product is checked again, only what is missing is added, and the visitor lands on the cart page.

= 0.1.0 =
* First release: Settings → Verity with the site key, the Pixel (consent settings and vendor tags), site search and website chat.
