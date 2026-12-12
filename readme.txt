=== Orboni for WP Travel Engine ===
Contributors: orboni
Tags: crypto, cryptocurrency, travel, booking, usdt
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take payments for your WP Travel Engine trip bookings in USDT, USDC, BTC, ETH and more, paid straight to your own wallets.

== Description ==

Orboni adds "Crypto" to WP Travel Engine's payment gateways. The traveller picks a date and the travellers on your trip page, fills in WP Travel Engine's checkout, chooses Crypto, presses Confirm Booking, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. Once the payment is final on the chain, WP Travel Engine records it, marks the booking Booked, and sends its own booking and payment emails, once.

It is for WP Travel Engine 6.7.1 or later (the free plugin), and one-time payments of a booking by a guest or a signed-in traveller: the whole price, or what WP Travel Engine asks now (the deposit of its Partial Payment add-on, or the remaining amount from its due-payment link). It should also work beside WP Travel Engine's add-ons, which run beside the free plugin rather than replacing it; that is unverified.

**What customers can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* When the traveller presses Confirm Booking, WP Travel Engine saves the booking as Pending and its payment as Pending, as it does for its own PayPal, and sends the traveller on to Orboni's payment page, in their language, with the trip, its date and the amount in your currency, WP Travel Engine's tax and fees included, as its checkout shows them. The booking holds its seats while the traveller pays.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook. WP Travel Engine records the payment as it records one of its own gateways': the payment Completed, the booking Booked, its paid and due amounts, and its Booking Confirmation and Payment Confirmation emails to you and the traveller, once. The traveller comes back to WP Travel Engine's thank-you page, which says the payment is complete.
* Without a webhook the plugin still reads the payment back when the traveller returns, and checks again by itself: a few minutes after the payment page opens and after it expires, until a day after it expired (Orboni still completes a payment that arrives that late), and every few hours for up to 14 days while a payment is on its way or held for your review.

**Built for real bookings**

* A booking waiting for its crypto payment holds its seats, as WP Travel Engine counts every booking that is not cancelled against a departure's "Maximum participants". While a payment is on its way, held for your review, or part paid, it keeps holding them.
* A payment page that runs out with nothing paid frees the seats: the booking is Canceled and its payment Failed. So does a page that cannot be read back (its key removed or replaced, Orboni not reached) a day after it ended, with a note; a payment found on it later is still recorded. A payment that still arrives within a day brings the booking back while its seats are still free and its trip ahead. If others have taken the seats meanwhile, or the trip has started, the money is recorded on the payment, the booking stays cancelled, never overbooked, the traveller is told not to pay again and to contact you, and you get an email to refund them or book another date.
* The traveller can pay a released booking again from "Pay with crypto" on its thank-you page: it books the same seats again while they are still free. The same payment page comes back while it has more than five minutes left, or whatever time it has left once a coin was chosen on it; a new page made in its place closes the old one while nothing is paid and no coin was chosen on it.
* The payment page's back link closes the page while nothing is paid and no coin was chosen on it, and frees the seats of a booking waiting for it; the thank-you page offers "Pay with crypto" to book them again. A payment of the rest of a booking leaves the booking as it is, and its thank-you page says the payment is still due. A page where a coin was chosen is left open (the traveller may have sent the payment from an exchange), the booking keeps its seats, and the thank-you page says so, with the way back to the page. Leaving a newer page this way keeps the booking's seats while an older page of it is still being paid (a coin chosen on it, or money on its way there). A page with a payment confirming, or one that has just run out, is not closed, so a payment sent in time is never held for review.
* The checkout sent again from the same browser (the traveller went back to correct a detail) takes up the same booking: corrected details reach the booking and a new payment page, and the old page is closed while nothing is paid on it. If Orboni cannot open the new page, the booking keeps its seats for the earlier page while it is still open. While its payment is on its way, held, or paid, the booking is not rewritten: the traveller is sent to its thank-you page instead. A booking released when its page ran out is taken up again only while its seats are still free, whatever way to pay is chosen, and holds them again; one whose seats were taken, whose trip has started, or that you cancelled is not: the traveller is sent to its thank-you page, told why, and the checkout sent once more makes a new booking. A second booking is never refused because an earlier one still waits.
* A payment you record another way on the booking's screen (a deposit paid in cash) lowers what crypto asks, and so does a lower price: the open payment page asking more is closed while the traveller has not started paying on it (no coin picked yet), the booking keeps its seats until that page would have run out, and "Pay with crypto" then asks only what is left, with the tax and fees WP Travel Engine would charge on it, and nothing once it is covered. A page left open because the traveller may be paying it is recorded when paid, and you get an email to send back what it paid over the booking's balance.
* While a booking's crypto payment page is open, or its money is on its way or held for your review, WP Travel Engine's link to pay the rest of it ("Pay Now") is refused with any way to pay, so one booking never has two payments open at once; a crypto page that ran out unpaid stops nothing. The traveller is sent to the crypto payment's thank-you page from the browser that made it, and stays on the checkout, told why, from any other: a payment's key never reaches anyone else. Once a booking is paid (with crypto, or another way), its crypto payments' pages with nothing paid and no coin chosen on them, still within their time, are closed at Orboni, so it cannot be paid twice: once the answer to the request that paid it is sent, or, when Orboni's webhook paid it, about a minute later by WP-Cron. A page Orboni does not answer about is tried again at the payment's next check. A page where a coin was chosen, or past its time, is left open; a payment that still arrives on it gets a note and an email to send it back.
* Underpaid payments, payments held for your review, and a booking whose price you raised after the page was made keep the booking Pending with a note, and you get one email about money that waits for you, once per payment page and reason. A payment whose money leaves the chain (a reorganisation or a double spend) is marked Failed, so the booking's paid amount no longer counts it; the booking is cancelled while its trip has not started and no other payment of it counts; one that has started, or that another payment paid part of, is left; you get an email either way. A transfer on its way, or money held for your review, that leaves the chain before it is final frees the booking's seats once its page has run out, and you get an email. Paid in full again, the payment is recorded again without WP Travel Engine's emails a second time, and the booking given back while its seats are free.
* A booking you cancel, refund, trash or delete, a payment you delete or mark Cancelled or Failed, and a checkout sent again with another way to pay have their crypto payment pages that can still be paid closed at Orboni, a page that ran out less than a day ago included: money that still arrives on one is held for your review in the Orboni dashboard. A page with a payment on its way is left open, and a note says so. Their thank-you pages no longer offer "Pay with crypto".
* A booking under $1, or in a currency Orboni does not take, is refused on the checkout before anything is saved. While crypto cannot take a payment it is left off the checkout when there is another way to pay (6.7's older "Default" checkout template lists every gateway switched on: there the checkout is refused when sent with crypto); when it is the only one, it stays and the checkout is refused, saying why, so WP Travel Engine never saves a booking as "Book Now Pay Later" by itself.
* What happened to each crypto payment is in the "Crypto payment (Orboni)" box on the booking's screen.
* Test keys let you try the whole flow before you take real payments, with WP Travel Engine's own Debug Mode (Payments → General). Each booking's payment keeps the mode it was made in: a test payment never gets a live payment page, nor a live one a test page.
* A visitor can try to open 20 crypto payment pages in 10 minutes, whether Orboni opens them or not, and can have 3 crypto bookings holding their seats at once. Reopening a page that is still open does not count. An IPv6 visitor is counted by their /64 network.

WP Travel Engine's Payment Currency (Settings → Currency) is the currency the page asks in: US, Canadian, Australian, New Zealand, Hong Kong, Singapore and Taiwan dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish, Norwegian and Icelandic kronur, lira, yen, won, yuan, rupees, rupiah, ringgit, Philippine, Mexican, Argentine and Chilean pesos, baht, shekels, reais, rand, hryvnias, dirhams, riyals and đồng. Orboni turns the amount into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the traveller pays that in the coin they pick. A payment is worth at least $1.

The guide: [orboni.com/docs/wp-travel-engine](https://orboni.com/docs/wp-travel-engine).

== Installation ==

1. Install and activate the plugin (WP Travel Engine 6.7.1 or later must be active).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the test secret key (`sk_test_…`) and the live secret key (`sk_live_…`).
4. In WordPress, go to WP Travel Engine → Settings → Payments → Crypto (Orboni), and paste the keys into Live Secret Key and Test Secret Key.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at the Webhook URL shown on that tab (`https://your-site.example/wp-json/orboni-wp-travel-engine/v1/webhook`), in test mode and in live mode, and paste their signing secrets (`whsec_…`) into Test Webhook Signing Secret and Live Webhook Signing Secret. Press Save Settings.
6. Under Payments → General, switch Crypto (Orboni) on among the Payment Gateways, turn Debug Mode on, press Save Settings, and book a trip with Crypto. Once it works, turn Debug Mode off: new bookings then use the live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Travellers pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= When does WP Travel Engine send its emails? =

As for its own PayPal: when the payment is recorded, WP Travel Engine sends its Booking Confirmation and Payment Confirmation emails (to you and to the traveller, as switched on under Settings → Emails → Notifications), once. Nothing is sent while the booking waits for its payment; an account WP Travel Engine creates for a new traveller is announced when they check out, as always.

= Does a booking waiting for payment hold its seats? =

Yes, while its payment page is open or a payment is on its way: WP Travel Engine counts every booking that is not cancelled against a departure's seats. When the page runs out with nothing paid, the booking is cancelled and its seats are free; so is a booking whose page cannot be read back a day after it ended.

= What if a payment arrives after the page ran out? =

Orboni completes a payment that arrives up to a day after its page expired. If the booking's seats are still free and its trip ahead, the booking comes back Booked with the payment. If others took the seats meanwhile, or the trip has started, the money is recorded on the payment, the booking stays cancelled, and you get an email to refund the traveller or book them another date.

= How does Debug Mode work with it? =

While WP Travel Engine's Debug Mode (Payments → General) is on, new bookings use the Test Secret Key and take no real money; turn it off and they use the Live Secret Key. Each payment keeps the mode it was made in: its payment pages, a new one from "Pay with crypto" included, are made and read back with the key of that mode.

= Can travellers pay a deposit, or the rest later? =

Crypto asks what WP Travel Engine asks now: the whole price, the deposit when its Partial Payment add-on asks one (unverified), or the remaining amount when the traveller pays from WP Travel Engine's due-payment link. A page for the rest that runs out, or that the traveller leaves by its back link, leaves the booking as it is, and its thank-you page offers "Pay with crypto" for what is still due. While a crypto payment page of the booking is open, or its money is on its way or held, the due-payment link sends the traveller to pay that one instead; once that page has run out unpaid, the rest can be paid any way.

= What happens if a traveller sends too little or too much? =

Too little: the payment page asks for the rest, and the booking keeps its seats with a note. If the page expires part paid, it stays so for you to settle with the traveller, and you get an email. Too much: the payment is recorded, and the notes say how much arrived in all; send the difference back from your own wallet. Only a payment far above the amount (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first; the booking keeps its seats until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there and record it in the Orboni dashboard; then record the refund on the booking in WP Travel Engine, or cancel the booking, as you would for any refund.

= Where are the logs? =

What happened to each crypto payment is in the "Crypto payment (Orboni)" box on the booking's screen. Requests and webhooks are written to the site's PHP error log (`wp-content/debug.log` with `WP_DEBUG_LOG` on), each line starting "Orboni for WP Travel Engine:", while the gateway's Debug Log is on; errors are written either way. Keys and signing secrets are never logged.

= Is there a limit on crypto payments from one visitor? =

Yes: 20 tries to open a crypto payment page from one address in 10 minutes (an IPv6 address counted by its /64 network), and 3 crypto bookings of one address holding their seats at once; reopening a payment page that is still open does not count. Past either, the checkout says why and nothing is saved. The address is the one your server sees, kept only as a salted hash. Behind a proxy or a CDN every traveller may arrive from the same address: the `orboni_wp_travel_engine_visitor_address` filter can give the visitor's own address (from the header your proxy sets), and `orboni_wp_travel_engine_limits` changes the numbers.

= Does it work with WP Travel Engine's add-ons? =

They add to the free plugin, which stays active, so the plugin should work beside them. Fixed starting dates, partial payment, extra services, coupons and the currency converter were not tried.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own bookings.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a traveller confirms a booking with Crypto chosen, or pays a booking again from its "Pay with crypto" link**, the plugin sends Orboni the amount and currency, the trip and its date, your site's name, the traveller's email address and language, the addresses to return the traveller to, the booking's and payment's WP Travel Engine ids and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the traveller a receipt.
* **When the traveller returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires (up to 14 days while a payment is on its way or held for your review), and for two days after it is paid**, the plugin asks Orboni for the payment's status by its session id. When the traveller leaves the payment page by its back link with nothing paid and no coin chosen on it, the plugin asks Orboni to close that page; when a new page replaces one with nothing paid and no coin chosen on it, to close the old one; when a booking is cancelled, refunded or deleted, or its payment deleted or switched to another way to pay, to close its pages that can still be paid; once a booking is paid, to close its crypto pages with nothing paid and no coin chosen on them.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-wp-travel-engine/v1/webhook`, signed with your endpoint's secret.
* The traveller pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. WP Travel Engine's checkout with Crypto chosen, saying where the traveller pays.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The gateway's tab in WP Travel Engine → Settings → Payments.
4. A booking paid with crypto, with its Crypto payment box.

== Changelog ==

= 1.0.2 =
* What the traveller is told now fits a crypto payment that does not hold its booking: a payment of the rest of a booking (WP Travel Engine's due-payment link), a booking another of its payments holds, or one you set by hand. Leaving its payment page by the back link no longer says the booking was released: it says the page was closed, nothing was paid, the payment is still due and the booking is unchanged. Its thank-you page no longer says the booking holds its seats, or that the payment confirms it: it says the payment is still due, on its way, or waiting for your review, and that it is recorded on the booking once it arrives. Its heading no longer says "Booking not confirmed" of a booking that is booked: it says "Payment not complete".
* A crypto payment whose page ran out while another payment of its booking was pending (the booking left to that one) no longer offers "Pay with crypto" beside it: its thank-you page says another payment of the booking is pending and asks the traveller to contact you first, headed "Payment not complete", and its pay link and the checkout sent again with Crypto make no page. Once that other payment is no longer pending, "Pay with crypto" and the checkout sent again with Crypto work again, and the booking waits for the crypto payment as any other: released if its page runs out unpaid.
* Under Crypto, the checkout of WP Travel Engine's due-payment link says the traveller pays what is due and the payment is recorded on the booking (it said the booking would be saved and hold its seats).
* Money that left the chain after it paid a booking: when the booking was cancelled for it, its thank-you page says the payment was reversed and the booking cancelled, headed "Booking cancelled" (it said the payment page closed before a payment arrived, or, when part of the money was left, that part of the payment arrived before the page closed); "Pay with crypto" books it again while its seats are free, unless part of the money is left, which the traveller is asked to settle with you (never "before paying again" once the booking was paid another way). A booking left as it was says the payment was reversed and is due again.
* A booking paid with crypto that you later cancel or refund no longer says the payment is complete and the booking confirmed: it says the booking was cancelled (or refunded) after the payment, headed so.
* The checkout sent again after its payment is complete says the payment is complete (it said the booking is paid, which a deposit does not make so).

= 1.0.1 =
* The email to you is logged as sent only when your site's mailer takes it; one it refuses is logged as not sent, and not tried again.
* Once a booking is paid (with crypto, or another way), its crypto payment pages with nothing paid and no coin chosen, still within their time, are closed at Orboni: when Orboni's webhook paid it, about a minute later by WP-Cron (or at the payment's next check), never while Orboni waits for the webhook's answer; otherwise once the answer to the request is sent. A page Orboni does not answer about is tried again at the payment's next check, its note written once. A page where a coin was chosen, or past its time, is no longer closed then (one that ran out was closed before): a payment that still arrives on it gets a note and an email to send it back.
* The payment page's back link leaves a page where a coin was chosen open, the booking keeping its seats, and the thank-you page links back to it. "Pay with crypto" and the checkout sent again reopen such a page whatever time it has left, and a page made for corrected details no longer closes it.
* While another request is recording the payment, the traveller coming back, or pressing "Pay with crypto", is told what the page shows: on its way only when it covers what is due, "does not cover" when it does not. "Pay with crypto" said "could not be checked" then.
* New notes and emails: money gone from a page that had been paid, or from a page of a booking that no longer waits for it; money held, part paid or gone on another page of a booking already paid. More money after a booking was paid, and a reversal that changed no booking, had a note only: they are emailed too now. Money on its way to a page of a booking that no longer waits for it gets a note, and an email once it lands or leaves the chain: such a page is checked for up to 14 days.
* A paid payment set to another status by someone else (its booking's screen, say) gets a note.
* A payment page Orboni keeps open past its end keeps its booking's seats: the page is checked again every quarter of an hour while it stays open, and the booking is released once it runs out unpaid.
* A booking keeps its seats while an older payment page of it is still open with a coin chosen on it, or has money on its way, held or paid that no webhook has brought yet (that payment is then recorded at once), and a payment there still pays the booking; leaving a newer page by its back link released the booking before. An older page that cannot be read keeps the seats only until a day after the newest page ended.
* The thank-you page after leaving a payment page by its back link says the booking holds its seats only when it does, that it was released when it was, and that the payment could not be checked when the booking could not be looked at just then; leaving an older page said the booking was released.
* While Orboni keeps a payment page open past its end, the booking counts that page as open, up to the page's own end when Orboni gives it a later one: a checkout Orboni refuses meanwhile no longer releases it.
* The checkout sent again just after its page was paid says the booking is paid (it said the payment was on its way).
* A payment on its way to a page of a booking that no longer waits for it is noted once, not again as the page's status moves on.
* A scheduled check that fails is set again for later.
* Uninstalling also removes the plugin's locks, the closes it kept for later and their scheduled events.

= 1.0.0 =
* First release: crypto among WP Travel Engine's payment gateways for trip bookings, in full or for what WP Travel Engine asks now, with a live and a test key that follow WP Travel Engine's Debug Mode; the booking holds its seats while it is paid and frees them when the page runs out; late payments recorded without ever overbooking a departure; a page that cannot be read back released a day after it ended; limits per visitor on tries and on bookings holding seats; WP Travel Engine's emails once; read-backs without a webhook; "Pay with crypto" to pay a released booking again.
