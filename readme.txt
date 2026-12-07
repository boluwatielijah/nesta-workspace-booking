=== Nesta Workspace Booking ===
Contributors: nestaworkspace
Tags: workspace, coworking, booking, reservations, elementor, holidays
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 0.4.4
License: GPLv2 or later

A custom workspace package and booking foundation for Nesta Workspace.

== Version 0.2.0 ==
* Public package pages under /spaces/ with a dedicated booking sidebar.
* Responsive package grid with desktop, tablet and mobile column controls.
* Elementor styling controls for card, image, typography, price, benefits and button.
* Package metadata for capacity, available spaces, operating hours, amenities and closed weekdays.
* Coupon code management and checkout-side coupon validation.
* Annual recurring Nigerian holiday date generation for fixed-date holidays and Easter.
* Automatic current-year and next-year holiday checks using WordPress scheduled tasks.
* Business calendar controls to mark imported holidays open or closed.
* Booking date, duration and price summary; server-side price calculation.
* Pending reservation expiry and initial capacity checks.
* Improved admin dashboard and settings panels.

== Installation ==
1. Back up your WordPress website and database.
2. In WordPress, open Plugins > Add New Plugin > Upload Plugin.
3. Upload the ZIP and activate the plugin.
4. Open Nesta Bookings > Workspace Packages and add/publish your packages.
5. Edit each package to set prices, capacity, available spaces, operating hours and audience labels.
6. Add the Elementor "Nesta Workspace Packages" widget to your pricing page.
7. Each published package has its own public detail page at /spaces/package-name/.
8. Visit Settings > Permalinks and click Save once if WordPress does not resolve the new /spaces/ links immediately.

== Holiday automation ==
The plugin automatically generates recurring Nigerian public-holiday dates for New Year's Day, Workers' Day, Democracy Day, Independence Day, Christmas Day, Boxing Day, Good Friday and Easter Monday. It generates the current and following year and checks daily through WordPress scheduled tasks. Eid dates and additional government-declared holidays can shift or be announced at short notice, so those still need to be reviewed and entered/confirmed in Business Calendar. Each generated date can be marked open or closed.

== Important development status ==
Version 0.4.1 includes Paystack checkout with server-side transaction verification, signed webhook handling, confirmed booking updates and emailed branded PDF receipts with direct PDF download. Paystack test mode should be used first. Remita and Flutterwave are not integrated. Complete end-to-end testing, email deliverability checks, capacity/concurrency testing and production hardening before accepting live payments.

The booking form creates a pending reservation that expires after 20 minutes. The capacity check is an initial safeguard and requires full concurrency and payment-flow testing before production use.


Version 0.2.2
- Fixed monthly membership totals to charge one calendar month as one unit.
- Totals use the selected number of hours, days, weeks or months.
- Server validates the end date against the selected duration before creating a reservation.


== Version 0.3.0 ==
* Replaced the WordPress theme's single-package header with a Nesta-owned package hero and breadcrumb.
* Removed the Space details, operating hours, closed days and Amenities blocks from package detail pages.
* Added a compact booking teaser; the booking form now opens in a responsive modal.
* Improved package detail typography, spacing, plan cards and responsive layout.
* Added a dedicated Spaces archive presentation with category navigation and curated package cards.
* Added Co-working Spaces, Event Spaces and Meeting Rooms package categories and automatic initial categorisation of existing packages by package title.
* Updated the pending-booking message to make clear that no payment has been collected.

== Version 0.4.4 ==
* Add an editable three-image gallery selector to package editing; selected photos display on each dedicated space page.

== Version 0.4.3 ==
* Add the supplied Daily, Weekly and Monthly plan descriptions and populate the provided Hot Desk tagline and About the space copy when those fields are empty.

== Version 0.4.2 ==
* Apply the supplied Hot Desk daily, weekly and monthly prices, and ensure the specified capacities, available spaces, 8:00 AM–6:00 PM hours and Sunday closures are reflected for recognised co-working package names.

== Version 0.4.1 ==
* Added the requested Daily, Weekly and Monthly plan labels and Hot Desk default prices when no plan prices have been saved.

== Version 0.4.0 ==
* Reworked the Spaces archive into a responsive left category sidebar with Co-work Spaces, Event Spaces and Meeting Rooms panels.
* Rebuilt dedicated package pages with a custom breadcrumb hero, image gallery, plan cards, space facts and a single booking modal.
* Restored the active WordPress theme header and footer on dedicated package pages.
* Removed front-end amenities and the always-visible booking form; customers open checkout from Book Space or Select Plan.
* Added editable audience labels for package cards and responsive layouts for mobile, tablet and desktop.
* Added Paystack server-initialised inline checkout, server-side amount/currency verification, webhook signature validation and booking confirmation.
* Added downloadable PDF receipts and customer email receipts after verified payment.
* Added booking date/status/payment filters and CSV export in the admin dashboard.
* Set default workspace hours to 8:00 AM–6:00 PM; mapped Sunday closure and audience defaults for recognised Hot Desk, Dedicated Desk and Private Office package names.

== Payment setup ==
Open Nesta Bookings > Settings. Enable Paystack, leave Test Mode enabled, and enter your Paystack test public key (pk_test_...) and secret key (sk_test_...). The plugin will reject keys that do not match the selected mode. Add the displayed Paystack webhook URL in your Paystack dashboard. Test payment completion is confirmed only after the server verifies the transaction reference, amount and NGN currency. A PDF receipt is generated and emailed after verification. Flutterwave and Remita are not integrated in this release.

Do not switch off Test Mode or use live keys until the full test flow has been checked on the live website. Keep secret keys private.
