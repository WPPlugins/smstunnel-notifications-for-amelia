<?php
/**
 * Uninstall SMSTunnel Notifications for Amelia
 *
 * @author Narcis Bodea <contact@narboweb.ro>
 * @copyright 2024-2026 NARBOWEB SRL
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Reminder schedule must not survive the plugin.
wp_clear_scheduled_hook('smstunnel_amelia_send_reminders');

delete_option('smstunnel_amelia_settings');
delete_option('smstunnel_amelia_reminded');
delete_option('smstunnel_amelia_reminder_tries');
delete_option('smstunnel_amelia_done');
