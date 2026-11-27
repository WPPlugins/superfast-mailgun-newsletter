<?php

/*
 Plugin Name: Superfast Mailgun for the Newsletter plugin
 Plugin URI: https://howfrankdidit.com/superfast-newsletters-with-mailgun
 Description: Integrates Newsletter with Mailgun API service.
 Version: 2.0.0
 Author: franciscus
 Author URI: http://howfrankdidit.com
 License: GPLv2 or later
 License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 Disclaimer: Use at your own risk. No warranty expressed or implied is provided.
 
 (c) Copyright 2021-2026 Frank Meijer
 
 */

if (!defined('ABSPATH')) exit;
      
// The (paid) pro version should be de-activated before this plugin is activated
register_activation_hook(__FILE__, 'sfmailgun_activate');

function sfmailgun_activate() {
    if (class_exists( 'SuperfastMailgunNewsletter', false )) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            'Please de-activate and delete Superfast Mailgun Pro before activating this enhanced free version.',
            'Plugin Activation Error',
            ['back_link' => true]
        );
    }
}

// Poll hook name
define('SFMAILGUN_POLL_HOOK', 'sfmailgun_poll');

add_action('newsletter_loaded', function ($version) {
    if ($version < '9.3.2') {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>Newsletter plugin upgrade required for Superfast Mailgun Addon.</p></div>';
        });
    } else {
        include __DIR__ . '/plugin.php';
        new SuperfastMailgunNewsletter('2.0.0');
    }
});
    
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook(SFMAILGUN_POLL_HOOK);
});
