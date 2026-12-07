=== Nesta Workspace Booking ===
Contributors: nestaworkspace
Tags: workspace, coworking, booking, reservations, elementor, holidays
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 0.3.0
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
5. Edit each package to set prices, capacity, available spaces, hours, benefits and amenities.
6. Add the Elementor "Nesta Workspace Packages" widget to your pricing page.
7. Each published package has its own public detail page at /spaces/package-name/.
8. Visit Settings > Permalinks and click Save once if WordPress does not resolve the new /spaces/ links immediately.

== Holiday automation ==
The plugin automatically generates recurring Nigerian public-holiday dates for New Year's Day, Workers' Day, Democracy Day, Independence Day, Christmas Day, Boxing Day, Good Friday and Easter Monday. It generates the current and following year and checks daily through WordPress scheduled tasks. Eid dates and additional government-declared holidays can shift or be announced at short notice, so those still need to be reviewed and entered/confirmed in Business Calendar. Each generated date can be marked open or closed.

== Important development status ==
This is an early development build. It creates pending booking records and calculates the displayed booking amount, but it does NOT yet collect payments. Paystack, Remita and Flutterwave checkout, payment verification/webhooks, customer accounts, refunds and full production hardening are not included in this build. Do not use it to accept real payments or treat pending bookings as confirmed.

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

== Payment status for 0.3.0 ==
Online payment is still not enabled in this build. The modal currently prepares and saves a pending booking request; it does not launch a gateway checkout, verify payment, generate a paid receipt, email a receipt or confirm a reservation. Those features require gateway credentials and a server-side verified payment flow.
