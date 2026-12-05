<?php
/**
 * Plugin Name: SMSTunnel Notifications for Amelia
 * Plugin URI: https://smstunnel.io/integrations/amelia
 * Description: Send SMS confirmations, reminders and cancellation notices for Amelia bookings, through your own phone via SMSTunnel. Optional end-to-end encryption.
 * Version: 1.0.2
 * Author: SMSTunnel.io
 * Author URI: https://smstunnel.io
 * Text Domain: smstunnel-notifications-for-amelia
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Requires Plugins: ameliabooking
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @author Narcis Bodea <contact@narboweb.ro>
 * @copyright 2024-2026 NARBOWEB SRL
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SMSTUNNEL_AMELIA_VERSION', '1.0.2');
define('SMSTUNNEL_AMELIA_OPTION', 'smstunnel_amelia_settings');
define('SMSTUNNEL_AMELIA_CRON', 'smstunnel_amelia_send_reminders');

/** A reminder that failed is tried again on the next runs, this many times in all. */
define('SMSTUNNEL_AMELIA_REMINDER_TRIES', 3);

/**
 * Shared recipient validation.
 *
 * Booking forms accept public input, so a number must never be trusted as-is:
 * premium-rate numbers are how a public form turns into someone else's revenue.
 */
if (!function_exists('smstunnel_satellite_validate_recipient')) {
    function smstunnel_satellite_validate_recipient($phone) {
        $phone = is_string($phone) ? trim($phone) : '';
        if ($phone === '') {
            return '';
        }

        if (function_exists('smstunnel_sanitize_recipient')) {
            return smstunnel_sanitize_recipient($phone);
        }

        if (function_exists('smstunnel_validate_e164')) {
            if (!smstunnel_validate_e164($phone)) {
                return '';
            }
        } elseif (!preg_match('/^\+[1-9]\d{6,14}$/', $phone)) {
            return '';
        }

        if (function_exists('smstunnel_is_premium_number') && smstunnel_is_premium_number($phone)) {
            return '';
        }

        return $phone;
    }
}

class SMSTunnel_Notifications_For_Amelia {

    private static $instance = null;

    /** Customer bookings noted before Amelia changes them: id => status and start. */
    private $watched = array();

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'add_menu_page'), 12);
        add_action('admin_init', array($this, 'register_settings'));
        // Puts the reminder check back if WordPress lost it (for example after a cron cleanup).
        add_action('admin_init', array(__CLASS__, 'restore_cron'));
        add_action('admin_notices', array($this, 'dependency_notice'));
        add_filter('plugin_row_meta', array($this, 'add_play_badge_to_plugin_row'), 10, 2);

        // Amelia booking lifecycle. The booking form fires amelia_after_booking_added,
        // while an appointment booked in the Amelia admin only fires amelia_after_appointment_added.
        add_action('amelia_after_booking_added', array($this, 'on_booking_added'), 10, 1);
        add_action('amelia_after_appointment_added', array($this, 'on_appointment_added'), 10, 1);

        // Cancellations and new times have no single "after" action in Amelia (the cancel
        // link in Amelia's emails fires none), so the bookings are noted before Amelia
        // changes them and compared with what was saved when the request ends.
        add_action('amelia_before_booking_canceled', array($this, 'watch_booking'), 10, 1);
        add_action('amelia_before_booking_rescheduled', array($this, 'watch_rescheduled'), 10, 2);
        add_action('amelia_before_appointment_status_updated', array($this, 'watch_appointment'), 10, 1);
        add_action('amelia_before_appointment_updated', array($this, 'watch_appointment'), 10, 1);
        add_action('shutdown', array($this, 'send_watched_changes'));

        // Reminders
        add_filter('cron_schedules', array($this, 'add_cron_schedule'));
        add_action(SMSTUNNEL_AMELIA_CRON, array($this, 'send_due_reminders'));
    }

    // ─────────────────────────── Settings ───────────────────────────

    public static function default_settings() {
        return array(
            'confirmation_enabled' => 'no',
            'confirmation_template' => __('Hi {customer_name}, your booking for {service} on {date} at {time} is confirmed.', 'smstunnel-notifications-for-amelia'),
            'reminder_enabled'     => 'no',
            'reminder_hours'       => 24,
            'reminder_template'    => __('Reminder: {service} on {date} at {time}. See you soon!', 'smstunnel-notifications-for-amelia'),
            'cancellation_enabled' => 'no',
            'cancellation_template' => __('Your booking for {service} on {date} at {time} has been cancelled.', 'smstunnel-notifications-for-amelia'),
            'admin_number'         => '',
            'admin_enabled'        => 'no',
            'admin_template'       => __('New booking: {service}, {customer_name} on {date} at {time}.', 'smstunnel-notifications-for-amelia'),
        );
    }

    public static function get_settings() {
        $saved = get_option(SMSTUNNEL_AMELIA_OPTION, array());
        return wp_parse_args(is_array($saved) ? $saved : array(), self::default_settings());
    }

    public function register_settings() {
        register_setting(
            'smstunnel_amelia_group',
            SMSTUNNEL_AMELIA_OPTION,
            array('sanitize_callback' => array($this, 'sanitize_settings'))
        );
    }

    public function sanitize_settings($input) {
        $out = self::default_settings();
        if (!is_array($input)) {
            return $out;
        }

        foreach (array('confirmation_enabled', 'reminder_enabled', 'cancellation_enabled', 'admin_enabled') as $flag) {
            $out[$flag] = (isset($input[$flag]) && $input[$flag] === 'yes') ? 'yes' : 'no';
        }

        foreach (array('confirmation_template', 'reminder_template', 'cancellation_template', 'admin_template') as $tpl) {
            if (isset($input[$tpl])) {
                $out[$tpl] = sanitize_textarea_field($input[$tpl]);
            }
        }

        // A reminder further out than a week is almost certainly a mistake,
        // and 0 would mean "send at the appointment time", which is useless.
        $hours = isset($input['reminder_hours']) ? absint($input['reminder_hours']) : 24;
        $out['reminder_hours'] = max(1, min(168, $hours));

        $admin_number = isset($input['admin_number']) ? sanitize_text_field($input['admin_number']) : '';
        $out['admin_number'] = $admin_number;

        // The number is kept as typed, so it can be corrected, but a number that
        // cannot be texted is pointed out now instead of failing silently later.
        if ($admin_number !== '' && smstunnel_satellite_validate_recipient($admin_number) === '') {
            add_settings_error(
                SMSTUNNEL_AMELIA_OPTION,
                'admin_number',
                __('Your number must be in international format, for example +40712345678. No copy of new bookings is sent until it is.', 'smstunnel-notifications-for-amelia')
            );
        }

        // Rescheduling the cron here keeps it in sync with the saved setting.
        self::reschedule_cron($out);

        return $out;
    }

    // ─────────────────────────── Dependencies ───────────────────────────

    private function amelia_active() {
        return defined('AMELIA_VERSION') || class_exists('AmeliaBooking\\Plugin') || function_exists('ameliaShortcode');
    }

    private function core_active() {
        return function_exists('smstunnel_send_sms');
    }

    public function dependency_notice() {
        // Only the people who can install and activate the missing plugins need these notices.
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return;
        }

        // Without the core plugin this page has no menu entry, so the missing-core
        // notice also has to show on the Plugins screen to be seen at all.
        $own_screen = strpos($screen->id, 'smstunnel-amelia') !== false;
        if (!$own_screen && 'plugins' !== $screen->id) {
            return;
        }

        if (!$this->core_active()) {
            echo '<div class="notice notice-error"><p>';
            echo wp_kses_post(__('<strong>SMSTunnel Notifications for Amelia</strong> requires the <strong>SMSTunnel</strong> plugin to be installed and active.', 'smstunnel-notifications-for-amelia'));
            echo '</p>';
            echo wp_kses_post(self::app_note());
            echo '</div>';
        }

        if (!$this->amelia_active()) {
            echo '<div class="notice notice-warning"><p>';
            echo wp_kses_post(__('<strong>SMSTunnel Notifications for Amelia</strong> could not detect Amelia. Notifications will only be sent once Amelia is active.', 'smstunnel-notifications-for-amelia'));
            echo '</p></div>';
        }
    }

    /**
     * Official Google Play badge, linked to the SMSTunnel app.
     *
     * The image ships with the plugin, so nothing is loaded from a remote host.
     *
     * @param int $height Badge height in pixels.
     * @return string Escaped HTML.
     */
    private static function play_badge($height = 48) {
        $height = (int) $height;

        return '<a href="' . esc_url('https://play.google.com/store/apps/details?id=io.smstunnel.app') . '" target="_blank" rel="noopener noreferrer">'
            . '<img src="' . esc_url(plugins_url('images/google-play-badge.png', __FILE__)) . '"'
            . ' alt="' . esc_attr__('Get it on Google Play', 'smstunnel-notifications-for-amelia') . '"'
            . ' width="' . (int) round($height * 646 / 250) . '" height="' . $height . '">'
            . '</a>';
    }

    /**
     * Short note about the phone app, followed by the badge.
     *
     * @return string Escaped HTML.
     */
    private static function app_note() {
        return '<p>' . esc_html__('You also need the SMSTunnel app on your phone.', 'smstunnel-notifications-for-amelia') . ' ' . self::play_badge() . '</p>';
    }

    /**
     * Add the Google Play badge to this plugin's row on the Plugins page.
     *
     * @param string[] $links Links in the plugin row.
     * @param string   $file  Basename of the plugin in this row.
     * @return string[] Links in the plugin row.
     */
    public function add_play_badge_to_plugin_row($links, $file) {
        if (plugin_basename(__FILE__) === $file) {
            $links[] = self::play_badge(28);
        }
        return $links;
    }

    // ─────────────────────────── Booking events ───────────────────────────

    /**
     * A booking made with the Amelia booking form (amelia_after_booking_added).
     *
     * @param array|null $result Amelia's booking result; 'booking' is the customer booking.
     */
    public function on_booking_added($result) {
        if (is_array($result) && isset($result['booking']['id'])) {
            $this->notify_new_booking((int) $result['booking']['id']);
        }
    }

    /**
     * An appointment booked in the Amelia admin (amelia_after_appointment_added).
     *
     * @param array|null $appointment The saved appointment with its bookings.
     */
    public function on_appointment_added($appointment) {
        if (!is_array($appointment) || empty($appointment['bookings']) || !is_array($appointment['bookings'])) {
            return;
        }

        foreach ($appointment['bookings'] as $booking) {
            if (!is_array($booking) || empty($booking['id'])) {
                continue;
            }
            // When a customer is added to an existing appointment, Amelia passes the whole
            // appointment and marks only the added booking as new. The others were texted
            // when they were made.
            if (array_key_exists('isNew', $booking) && empty($booking['isNew'])) {
                continue;
            }
            $this->notify_new_booking((int) $booking['id']);
        }
    }

    private function notify_new_booking($booking_id) {
        $row = $this->load_booking($booking_id);
        if (!$row) {
            return;
        }

        // Each booking is announced once, whatever Amelia fires later for it.
        if (!$this->mark_once('new', $booking_id)) {
            return;
        }

        $settings = self::get_settings();

        // A pending booking is not confirmed yet: the customer gets the confirmation
        // when it is approved (see send_watched_changes()).
        if ($settings['confirmation_enabled'] === 'yes' && 'approved' === $row->booking_status) {
            $this->notify_customer($row, $settings['confirmation_template'], 'amelia-confirmation', $this->key('confirmation', $row));
        }

        if ($settings['admin_enabled'] === 'yes' && !empty($settings['admin_number'])) {
            $this->send($settings['admin_number'], $settings['admin_template'], $this->row_to_data($row), 'amelia-admin', $this->key('admin', $row));
        }
    }

    /** amelia_before_booking_canceled: one customer booking is about to be cancelled. */
    public function watch_booking($booking) {
        if (is_array($booking) && !empty($booking['id'])) {
            $this->watch('cb.id = %d', (int) $booking['id']);
        }
    }

    /** amelia_before_appointment_status_updated / _updated: every booking of the appointment. */
    public function watch_appointment($appointment) {
        if (is_array($appointment) && !empty($appointment['id'])) {
            $this->watch('cb.appointmentId = %d', (int) $appointment['id']);
        }
    }

    /** amelia_before_booking_rescheduled: one booking, or the whole appointment when moved in the admin. */
    public function watch_rescheduled($old_appointment, $booking = null) {
        if (is_array($booking) && !empty($booking['id'])) {
            $this->watch_booking($booking);
        } else {
            $this->watch_appointment($old_appointment);
        }
    }

    private function watch($where, $id) {
        if (!$this->core_active()) {
            return;
        }

        foreach ($this->find_bookings($where, array($id)) as $row) {
            $key = (int) $row->booking_id;
            // The first note is the state before this request changed anything.
            if (!isset($this->watched[$key])) {
                $this->watched[$key] = array('status' => $row->booking_status, 'start' => $row->bookingStart);
            }
        }
    }

    /**
     * Compares the noted bookings with what Amelia saved, once the request is over:
     * - approved or pending, then canceled or rejected: the cancellation notice;
     * - pending, then approved: the confirmation;
     * - approved, with a new start time: a new confirmation.
     */
    public function send_watched_changes() {
        if (empty($this->watched)) {
            return;
        }

        $watched = $this->watched;
        $this->watched = array();
        $settings = self::get_settings();
        $active = array('approved', 'pending');

        foreach ($watched as $booking_id => $before) {
            if (!in_array($before['status'], $active, true)) {
                continue;
            }

            $row = $this->load_booking($booking_id);
            if (!$row) {
                continue;
            }

            if (in_array($row->booking_status, array('canceled', 'rejected'), true)) {
                // A rejected booking is lost for the customer just like a cancelled one,
                // and without a text they would keep waiting for an answer.
                if ($settings['cancellation_enabled'] === 'yes') {
                    $source = 'rejected' === $row->booking_status ? 'amelia-rejection' : 'amelia-cancellation';
                    $this->notify_customer($row, $settings['cancellation_template'], $source, $this->key('cancellation', $row));
                }
            } elseif ('approved' === $row->booking_status && 'pending' === $before['status']) {
                if ($settings['confirmation_enabled'] === 'yes'
                    && $this->notify_customer($row, $settings['confirmation_template'], 'amelia-confirmation', $this->key('confirmation', $row))) {
                    $this->skip_reminder_if_due($row, $settings);
                }
            } elseif ('approved' === $row->booking_status && $row->bookingStart !== $before['start']) {
                // Reuse the confirmation text: from the customer's point of view a
                // reschedule is simply a new confirmed time.
                if ($settings['confirmation_enabled'] === 'yes'
                    && $this->notify_customer($row, $settings['confirmation_template'], 'amelia-reschedule', $this->key('reschedule', $row))) {
                    $this->skip_reminder_if_due($row, $settings);
                }
            }
        }
    }

    /**
     * A confirmation sent inside the reminder's lead time already tells the customer the
     * time, so the reminder for that start is recorded as done instead of following
     * a few minutes later.
     */
    private function skip_reminder_if_due($row, $settings) {
        if ($settings['reminder_enabled'] !== 'yes') {
            return;
        }

        $start = strtotime($row->bookingStart . ' UTC');
        $lead  = absint($settings['reminder_hours']) * HOUR_IN_SECONDS;
        if (!$start || $start <= time() || $start > time() + $lead) {
            return;
        }

        $sent = get_option('smstunnel_amelia_reminded', array());
        $sent = is_array($sent) ? $sent : array();
        $sent[$row->booking_id . '@' . $row->bookingStart] = time();
        update_option('smstunnel_amelia_reminded', $sent, false);
    }

    /**
     * Records that something was done for a booking. Returns false if it already was.
     *
     * @param string $what       What was done, for example 'new'.
     * @param int    $booking_id Amelia customer booking id.
     * @return bool
     */
    private function mark_once($what, $booking_id) {
        $done = get_option('smstunnel_amelia_done', array());
        $done = is_array($done) ? $done : array();
        $key  = $what . ':' . (int) $booking_id;

        if (isset($done[$key])) {
            return false;
        }

        // Older than 90 days can no longer come back from Amelia as new.
        $cutoff = time() - 90 * DAY_IN_SECONDS;
        foreach ($done as $k => $when) {
            if ($when < $cutoff) {
                unset($done[$k]);
            }
        }

        $done[$key] = time();
        update_option('smstunnel_amelia_done', $done, false);
        return true;
    }

    /**
     * A key the SMSTunnel server uses to send a text only once, even if the request
     * is repeated after a timeout (the server remembers it for 24 hours).
     */
    private function key($what, $row) {
        return 'amelia-' . $what . '-' . substr(md5(home_url()), 0, 10) . '-' . (int) $row->booking_id . '-' . (int) strtotime($row->bookingStart . ' UTC');
    }

    // ─────────────────────────── Reminders (cron) ───────────────────────────

    public function add_cron_schedule($schedules) {
        if (!isset($schedules['smstunnel_amelia_15min'])) {
            $schedules['smstunnel_amelia_15min'] = array(
                'interval' => 15 * MINUTE_IN_SECONDS,
                // Not translated: WordPress or another plugin can ask for the schedules
                // before translations may be loaded, and only a cron screen shows this name.
                'display'  => 'Every 15 minutes (SMSTunnel Amelia reminders)',
            );
        }
        return $schedules;
    }

    public static function reschedule_cron($settings = null) {
        $settings = $settings ? $settings : self::get_settings();
        $scheduled = wp_next_scheduled(SMSTUNNEL_AMELIA_CRON);

        if ($settings['reminder_enabled'] === 'yes') {
            if (!$scheduled) {
                wp_schedule_event(time() + 60, 'smstunnel_amelia_15min', SMSTUNNEL_AMELIA_CRON);
            }
        } elseif ($scheduled) {
            wp_unschedule_event($scheduled, SMSTUNNEL_AMELIA_CRON);
        }
    }

    /** admin_init: only adds the check back when reminders are on and it is missing. */
    public static function restore_cron() {
        $settings = self::get_settings();
        if ($settings['reminder_enabled'] === 'yes' && !wp_next_scheduled(SMSTUNNEL_AMELIA_CRON)) {
            self::reschedule_cron($settings);
        }
    }

    /**
     * Sends reminders for appointments starting within the lead time.
     *
     * Runs every 15 minutes. Everything that starts within the lead time is due,
     * so a late or skipped run (WP-Cron only runs when the site has visitors) still
     * sends; a booking made after its reminder was due already got the confirmation
     * and is left out. Every customer booking that was texted is recorded with its
     * start time, so an overlapping or retried run cannot text the same person twice.
     */
    public function send_due_reminders() {
        $settings = self::get_settings();
        if ($settings['reminder_enabled'] !== 'yes' || !$this->core_active() || !$this->amelia_active()) {
            return;
        }

        global $wpdb;
        $appointments = $wpdb->prefix . 'amelia_appointments';

        // If Amelia isn't installed there is nothing to query.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $appointments));
        if ($table_exists !== $appointments) {
            return;
        }

        // Amelia stores every date in UTC.
        $lead = absint($settings['reminder_hours']) * HOUR_IN_SECONDS;
        $now  = time();
        $rows = $this->find_bookings(
            "a.bookingStart > %s AND a.bookingStart <= %s AND a.status = 'approved' AND cb.status = 'approved'
               AND (cb.created IS NULL OR cb.created <= DATE_SUB(a.bookingStart, INTERVAL %d SECOND))",
            array(gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + $lead), $lead)
        );

        if (empty($rows)) {
            return;
        }

        $sent = get_option('smstunnel_amelia_reminded', array());
        if (!is_array($sent)) {
            $sent = array();
        }
        $tries = get_option('smstunnel_amelia_reminder_tries', array());
        if (!is_array($tries)) {
            $tries = array();
        }

        foreach ($rows as $row) {
            // Per customer booking, so every customer of a group appointment is
            // reminded, and per start time, so a moved appointment is reminded again.
            $key = $row->booking_id . '@' . $row->bookingStart;
            if (isset($sent[$key])) {
                continue;
            }

            // A reminder that keeps failing (no phone linked, a number that cannot be
            // texted) is not tried on every run until the appointment.
            if (isset($tries[$key]) && $tries[$key] >= SMSTUNNEL_AMELIA_REMINDER_TRIES) {
                continue;
            }

            // Re-read inside the loop: a confirmation sent in another request may have
            // recorded this reminder as done in the meantime.
            $fresh = get_option('smstunnel_amelia_reminded', array());
            if (is_array($fresh) && isset($fresh[$key])) {
                $sent[$key] = $fresh[$key];
                continue;
            }

            if ($this->notify_customer($row, $settings['reminder_template'], 'amelia-reminder', $this->key('reminder', $row))) {
                $sent = is_array($fresh) ? $fresh : $sent;
                $sent[$key] = time();
                update_option('smstunnel_amelia_reminded', $sent, false);
                unset($tries[$key]);
            } else {
                $tries[$key] = (isset($tries[$key]) ? $tries[$key] : 0) + 1;
            }
            update_option('smstunnel_amelia_reminder_tries', $tries, false);
        }

        // Keep the ledgers from growing forever: past the longest lead time (a week)
        // an entry can no longer match an upcoming appointment.
        $cutoff = time() - WEEK_IN_SECONDS - DAY_IN_SECONDS;
        foreach ($sent as $id => $when) {
            if ($when < $cutoff) {
                unset($sent[$id]);
            }
        }
        foreach ($tries as $id => $count) {
            $start = strtotime(substr($id, strpos($id, '@') + 1) . ' UTC');
            if (!$start || $start < time()) {
                unset($tries[$id]);
            }
        }

        update_option('smstunnel_amelia_reminded', $sent, false);
        update_option('smstunnel_amelia_reminder_tries', $tries, false);
    }

    // ─────────────────────────── Helpers ───────────────────────────

    /**
     * Reads customer bookings straight from Amelia's tables.
     *
     * Amelia's action payloads differ between the booking form, the admin and the
     * cancel link, and often leave out the customer, service or employee, so every
     * message is built from what Amelia saved instead.
     *
     * @param string $where SQL condition with prepare() placeholders.
     * @param array  $args  Values for the placeholders.
     * @return object[] Rows.
     */
    private function find_bookings($where, $args) {
        global $wpdb;
        $t = $wpdb->prefix . 'amelia_';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Amelia's own tables, named from $wpdb->prefix; $where is a fixed string from this class and every value goes through prepare().
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT cb.id AS booking_id, cb.status AS booking_status, cb.price,
                    a.bookingStart, a.notifyParticipants, s.name AS service_name,
                    u.firstName, u.lastName, u.phone,
                    e.firstName AS employee_first_name, e.lastName AS employee_last_name
             FROM {$t}customer_bookings cb
             INNER JOIN {$t}appointments a ON a.id = cb.appointmentId
             INNER JOIN {$t}users u ON u.id = cb.customerId
             LEFT JOIN {$t}services s ON s.id = a.serviceId
             LEFT JOIN {$t}users e ON e.id = a.providerId
             WHERE {$where}",
            $args
        ));
        // phpcs:enable

        return is_array($rows) ? $rows : array();
    }

    private function load_booking($booking_id) {
        $rows = $this->find_bookings('cb.id = %d', array((int) $booking_id));
        return $rows ? $rows[0] : null;
    }

    private function row_to_data($row) {
        // Amelia stores the start in UTC; show it in the site's time zone.
        $local = get_date_from_gmt($row->bookingStart);
        $ts    = $local ? strtotime($local) : 0;

        return array(
            'customer_name' => trim($row->firstName . ' ' . $row->lastName),
            'service'       => (string) $row->service_name,
            'date'          => $ts ? date_i18n(get_option('date_format'), $ts) : '',
            'time'          => $ts ? date_i18n(get_option('time_format'), $ts) : '',
            'employee'      => trim($row->employee_first_name . ' ' . $row->employee_last_name),
            'price'         => (string) $row->price,
        );
    }

    /**
     * Texts the customer of a booking, unless "Notify the customer(s)" was turned
     * off for that appointment in Amelia (Amelia then tells the customer nothing).
     */
    private function notify_customer($row, $template, $source, $idempotency_key = '') {
        if (isset($row->notifyParticipants) && '0' === (string) $row->notifyParticipants) {
            return false;
        }

        return $this->send($row->phone, $template, $this->row_to_data($row), $source, $idempotency_key);
    }

    private function render($template, $data) {
        $replacements = array(
            '{customer_name}' => isset($data['customer_name']) ? $data['customer_name'] : '',
            '{service}'       => isset($data['service']) ? $data['service'] : '',
            '{date}'          => isset($data['date']) ? $data['date'] : '',
            '{time}'          => isset($data['time']) ? $data['time'] : '',
            '{employee}'      => isset($data['employee']) ? $data['employee'] : '',
            '{price}'         => isset($data['price']) ? $data['price'] : '',
            '{site_name}'     => get_bloginfo('name'),
        );

        return trim(str_replace(array_keys($replacements), array_values($replacements), $template));
    }

    private function send($phone, $template, $data, $source, $idempotency_key = '') {
        if (!$this->core_active()) {
            return false;
        }

        $recipient = smstunnel_satellite_validate_recipient($phone);
        if ($recipient === '') {
            return false;
        }

        $message = $this->render($template, $data);
        if ($message === '') {
            return false;
        }

        $args = array('source' => $source);
        if ($idempotency_key !== '') {
            // Recent versions of the SMSTunnel plugin pass it on; older ones ignore it.
            $args['idempotency_key'] = $idempotency_key;
        }
        $result = smstunnel_send_sms($recipient, $message, $args);
        // smstunnel_send_sms() answers an array with 'success' (a failed send is not a WP_Error), so only a
        // text the server accepted counts as sent; a failed reminder is tried again on the next runs.
        return is_array($result) && !empty($result['success']);
    }

    // ─────────────────────────── Admin page ───────────────────────────

    public function add_menu_page() {
        add_submenu_page(
            'smstunnel',
            __('SMS for Amelia', 'smstunnel-notifications-for-amelia'),
            __('SMS for Amelia', 'smstunnel-notifications-for-amelia'),
            'manage_options',
            'smstunnel-amelia',
            array($this, 'render_page')
        );
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'smstunnel-notifications-for-amelia'));
        }

        $s = self::get_settings();
        $next = wp_next_scheduled(SMSTUNNEL_AMELIA_CRON);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('SMSTunnel Notifications for Amelia', 'smstunnel-notifications-for-amelia'); ?></h1>

            <?php echo wp_kses_post(self::app_note()); ?>

            <p><?php esc_html_e('Available placeholders:', 'smstunnel-notifications-for-amelia'); ?>
                <code>{customer_name}</code> <code>{service}</code> <code>{date}</code>
                <code>{time}</code> <code>{employee}</code> <code>{price}</code> <code>{site_name}</code>
            </p>

            <form method="post" action="options.php">
                <?php settings_fields('smstunnel_amelia_group'); ?>
                <?php $o = SMSTUNNEL_AMELIA_OPTION; ?>

                <h2><?php esc_html_e('Booking confirmation', 'smstunnel-notifications-for-amelia'); ?></h2>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Enable', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[confirmation_enabled]" value="yes" <?php checked($s['confirmation_enabled'], 'yes'); ?>>
                            <?php esc_html_e('Send an SMS to the customer when a booking is confirmed (a pending booking: when you approve it)', 'smstunnel-notifications-for-amelia'); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Message', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><textarea name="<?php echo esc_attr($o); ?>[confirmation_template]" rows="3" class="large-text"><?php echo esc_textarea($s['confirmation_template']); ?></textarea></td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Appointment reminder', 'smstunnel-notifications-for-amelia'); ?></h2>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Enable', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td>
                            <label><input type="checkbox" name="<?php echo esc_attr($o); ?>[reminder_enabled]" value="yes" <?php checked($s['reminder_enabled'], 'yes'); ?>>
                            <?php esc_html_e('Send a reminder before the appointment', 'smstunnel-notifications-for-amelia'); ?></label>
                            <?php if ($next): ?>
                                <p class="description"><?php
                                    /* translators: %s: next scheduled check time */
                                    printf(esc_html__('Next check: %s', 'smstunnel-notifications-for-amelia'), esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', $next), 'Y-m-d H:i')));
                                ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Hours before', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><input type="number" min="1" max="168" name="<?php echo esc_attr($o); ?>[reminder_hours]" value="<?php echo esc_attr($s['reminder_hours']); ?>" class="small-text">
                            <p class="description"><?php esc_html_e('Between 1 and 168 hours (7 days).', 'smstunnel-notifications-for-amelia'); ?></p></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Message', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><textarea name="<?php echo esc_attr($o); ?>[reminder_template]" rows="3" class="large-text"><?php echo esc_textarea($s['reminder_template']); ?></textarea></td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Cancellation', 'smstunnel-notifications-for-amelia'); ?></h2>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Enable', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[cancellation_enabled]" value="yes" <?php checked($s['cancellation_enabled'], 'yes'); ?>>
                            <?php esc_html_e('Notify the customer when a booking is cancelled or rejected', 'smstunnel-notifications-for-amelia'); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Message', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><textarea name="<?php echo esc_attr($o); ?>[cancellation_template]" rows="3" class="large-text"><?php echo esc_textarea($s['cancellation_template']); ?></textarea></td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Notify the business', 'smstunnel-notifications-for-amelia'); ?></h2>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Enable', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[admin_enabled]" value="yes" <?php checked($s['admin_enabled'], 'yes'); ?>>
                            <?php esc_html_e('Send an SMS to your own number on every new booking', 'smstunnel-notifications-for-amelia'); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Your number', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><input type="text" name="<?php echo esc_attr($o); ?>[admin_number]" value="<?php echo esc_attr($s['admin_number']); ?>" class="regular-text" placeholder="+40712345678"></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Message', 'smstunnel-notifications-for-amelia'); ?></th>
                        <td><textarea name="<?php echo esc_attr($o); ?>[admin_template]" rows="3" class="large-text"><?php echo esc_textarea($s['admin_template']); ?></textarea></td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    // ─────────────────────────── Activation ───────────────────────────

    public static function activate() {
        // Activation runs after plugins_loaded, so the 15-minute schedule has to be
        // registered here or wp_schedule_event() rejects it.
        self::get_instance();
        self::reschedule_cron();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(SMSTUNNEL_AMELIA_CRON);
    }
}

register_activation_hook(__FILE__, array('SMSTunnel_Notifications_For_Amelia', 'activate'));
register_deactivation_hook(__FILE__, array('SMSTunnel_Notifications_For_Amelia', 'deactivate'));

add_action('plugins_loaded', array('SMSTunnel_Notifications_For_Amelia', 'get_instance'));
