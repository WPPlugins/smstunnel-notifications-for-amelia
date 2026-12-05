=== SMSTunnel Notifications for Amelia ===
Contributors: narcisbodea, nicunarcisbodea
Tags: sms, amelia, booking, appointment reminders, notifications
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send SMS confirmations, reminders and cancellation notices for Amelia bookings, through your own phone. App on Google Play.

== Description ==

**[Get the SMSTunnel app on Google Play](https://play.google.com/store/apps/details?id=io.smstunnel.app)**

SMSTunnel Notifications for Amelia sends SMS messages for your Amelia bookings using your own Android phone and your own SIM card, through the SMSTunnel service.

The texts are sent from your own Android phone and number. You link the phone to your site by QR code in the main SMSTunnel plugin, and you can remove that connection anytime from the SMSTunnel app.

**End-to-end encryption.** Turn it on in the SMSTunnel plugin and these texts are encrypted for your phone before they leave WordPress, so only your phone can read the words. After your phone sends it, a text travels over the mobile network like any other SMS.

This is a third-party integration built by SMSTunnel.io. It is not affiliated with, endorsed by, or sponsored by Amelia or its trademark owner.

**What it sends:**

* Booking confirmation to the customer, when the booking is approved (a pending booking gets it when you approve it)
* Appointment reminder a configurable number of hours before (1 to 168)
* Cancellation notice, also when you reject a booking
* A new confirmation when an appointment is moved to another time
* A copy to your own number on every new booking

It works for appointments booked on your site and for appointments you book, approve, reject, cancel or move in the Amelia admin. Texts to the customer follow Amelia's "Notify the customer(s)" option.

Not covered yet: Amelia events, the later bookings of a recurring booking, the waiting list, and approving or rejecting with the links in Amelia's emails.

**Why reminders matter:** no-shows are the most expensive problem in appointment-based businesses. A reminder the day before is the single cheapest way to reduce them.

**Placeholders:** {customer_name}, {service}, {date}, {time}, {employee}, {price}, {site_name}

**Requirements:**

* WordPress 5.0 or higher
* PHP 7.4 or higher
* Amelia booking plugin
* SMSTunnel plugin (for sending SMS)

== Installation ==

1. Install and activate the SMSTunnel plugin, install the SMSTunnel app on your Android phone from Google Play (https://play.google.com/store/apps/details?id=io.smstunnel.app), and pair the phone.
2. Install and activate Amelia.
3. Upload the plugin files to the `/wp-content/plugins/smstunnel-notifications-for-amelia` directory, or install the plugin through the WordPress plugins screen directly, and activate it.
4. Go to SMSTunnel > SMS for Amelia to enable the notifications you want.

== Frequently Asked Questions ==

= Do I need the SMSTunnel plugin? =

Yes. This add-on sends messages through the main SMSTunnel plugin, which handles the connection to your paired phone.

= How are reminders scheduled? =

A background task runs every 15 minutes and looks for appointments starting within the configured lead time. Each appointment is recorded once it has been texted, so a customer is never reminded twice. A booking made, approved or moved less than that many hours ahead gets the confirmation only. A reminder that cannot be sent is tried at most 3 times.

= Can a customer get the same text twice? =

Each booking is announced once. With a recent version of the SMSTunnel plugin, every text also carries a key that the SMSTunnel service uses to send it only once, even if WordPress repeats the request after a timeout.

= Are phone numbers validated? =

Yes. Booking forms accept public input, so numbers are validated and premium-rate numbers are rejected before anything is sent.

== External Services ==

This plugin relies on the SMSTunnel service to deliver SMS notifications. When a notification is triggered, the recipient phone number and the message content are transmitted to the SMSTunnel API, which forwards them to your own paired Android device for delivery.

This service is provided by SMSTunnel.io (NARBOWEB SRL):

* **Service**: SMSTunnel.io (NARBOWEB SRL)
* **Service URL**: https://smstunnel.io
* **When data is sent**: Only when a booking notification is triggered and you have enabled that notification.
* **Data sent**: The recipient phone number, the SMS message content, and the booking details you include in the message template.
* **Privacy Policy**: https://smstunnel.io/privacy
* **Terms of Service**: https://smstunnel.io/terms

This plugin is a third-party integration and is not affiliated with, endorsed by, or sponsored by Amelia or its trademark owner. "Amelia" is a trademark of its owner.

== Changelog ==

= 1.0.2 =
* Fixed: A pending booking no longer gets "is confirmed". The customer gets the confirmation when you approve the booking.
* Fixed: Adding a customer to an existing appointment in the Amelia admin no longer texts the customers who were already booked, or sends you a second copy for them.
* Fixed: A reminder that fails is tried at most 3 times, instead of every 15 minutes until the appointment.
* Fixed: An appointment approved or moved shortly before it starts gets one text, not a confirmation and then a reminder.
* Fixed: The reminder check is put back if WordPress loses it.
* Changed: A rejected booking gets the cancellation notice.
* Changed: "Your number" is checked when you save, with a message if it is not in international format.
* Changed: The default text to your number uses a comma instead of a dash, so it fits in fewer SMS parts.

= 1.0.1 =
* Fixed: Appointments booked from the Amelia admin now send the confirmation to the customer and the copy to your number.
* Fixed: The cancellation notice is now sent when an appointment is cancelled from the Amelia admin (status change or appointment edit) or with the cancel link in Amelia's emails.
* Fixed: Dates and times in reminders are shown in your site's time zone.
* Fixed: Reminders are no longer missed when the background task runs late, each customer of a group appointment gets one, and an appointment moved to another time is reminded again.
* Fixed: The {employee} placeholder is now filled in.
* Fixed: Reminders keep running after the plugin is deactivated and activated again.
* Changed: An appointment moved in the Amelia admin (edit or calendar) gets a new confirmation.
* Changed: Texts to the customer follow Amelia's "Notify the customer(s)" option.
* Changed: The notice about Amelia not being active is also shown on the Plugins screen.

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 1.0.2 =
Pending bookings are confirmed when you approve them, rejected bookings get the cancellation notice, and no customer gets the same text twice.

= 1.0.1 =
Notifications now work for appointments booked, cancelled or moved in the Amelia admin, and reminders show the right time.

= 1.0.0 =
Initial release.
