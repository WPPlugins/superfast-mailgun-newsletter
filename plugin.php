<?php
if (!defined('ABSPATH')) exit;

include __DIR__ . '/mailer.php';

class SuperfastMailgunNewsletter extends NewsletterMailerAddon {

    /* @var SuperfastMailgunNewsletter */
    private static $instance = null;
   
    function __construct($version) {
        parent::__construct('sfmailgun', $version, __DIR__);
        self::$instance = $this;
        $this->menu_title = 'Superfast Mailgun';
        $this->setup_options();
	    if (is_admin()) {
            add_action('plugins_loaded', array($this, 'hook_load_textdomain'));
        }
    }

    public static function instance() {
        return self::$instance;
    }
    
    function setup_options() {
        parent::setup_options();
        $this->merge_defaults(array(
                    'max_emails' => 1200, // Should be called 'speed'
                    'also_transactional' => true,
                    'verifyssl' => true,  
                    'polling_schedule' => 'sfmailgunpoll',
        ));
    }

    function hook_load_textdomain() {
        // Override textdomain loaded by superclass NewsletterAddon
        //load_plugin_textdomain( 'superfast-mailgun-newsletter', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }

    function init() {
        parent::init();
        
        if (!empty($this->options['enabled'])) {

            add_filter('cron_schedules', array($this, 'hook_cron_schedules'), 20); // ignored if priority is 10
            add_action(SFMAILGUN_POLL_HOOK, array($this, 'poll'));
        }
        
        if (is_admin()) {
            
            if (!defined('DOING_CRON') || !DOING_CRON) {
                $new_schedule = 'sfmailgunpoll';
                if (array_key_exists( $this->options['polling_schedule'], wp_get_schedules()) ) {
                    $new_schedule = $this->options['polling_schedule'];
                }
                $current_schedule = wp_get_schedule(SFMAILGUN_POLL_HOOK);
                if ($current_schedule === false) {
                    wp_schedule_event(time() + 60, $new_schedule, SFMAILGUN_POLL_HOOK);
                } elseif ($current_schedule != $new_schedule) {
                    wp_clear_scheduled_hook(SFMAILGUN_POLL_HOOK);
                    wp_schedule_event(time() + 60, $new_schedule, SFMAILGUN_POLL_HOOK);                    
                }
            }
        }
    }
    
    function hook_cron_schedules($schedules) {
        // add a schedule to the existing set
        $schedules['sfmailgunpoll'] = array(
            'interval' => 60*30, // 30 minutes
            'display' => __('Every 30 minutes', 'superfast-mailgun-newsletter'),
        );
        $schedules['sfmailgunpoll20'] = array(
            'interval' => 60*20, // 20 minutes
            'display' => __('Every 20 minutes', 'superfast-mailgun-newsletter'),
        );
        $schedules['sfmailgunpoll10'] = array(
            'interval' => 60*10, // 10 minutes
            'display' => __('Every 10 minutes', 'superfast-mailgun-newsletter'),
        );
        return $schedules;
    }   
    
    /****************************** mailer registered with TNP **************************************/
    
    function get_mailer() {
        static $mailer = null;
        if (!$mailer) {
            $mailer = new SuperfastMailgunMailer($this->name, $this->options);
        }
        return $mailer;
    }
    
    /**************************************** EVENT POLLING ****************************************/
   
    var $poll_result; // used by index.php in Bounces tab

    function poll() {
        $newsletter = Newsletter::instance();
		$stats = NewsletterStatistics::instance();
		$logger = $this->get_logger();
		
        // The most recent events returned by the events API may not contain all the events that occurred by that time.
        // See https://documentation.mailgun.com/api-events.html#event-polling
        // So avoid querying events that occurred in the last 30 minutes (this duration was recommended by Mailgun support)
        $starttime = $this->get_last_run();
        $endtime = time() - 30*60;

		// Event types: https://documentation.mailgun.com/en/latest/api-events.html#event-types
        $eventlist = array('rejected', 'complained', 'failed', 'unsubscribed', 'opened', 'clicked');
        
        $encoded_eventlist = '(' . urlencode(implode(' OR ', $eventlist)) . ')';
        $url = 'https://api:' . $this->options['api_key'] . '@' . $this->get_mailer()->get_api_domain() . '/events?event=' . $encoded_eventlist . 
                '&begin=' . $starttime . '&end=' . $endtime . '&limit=300&severity=' . urlencode('(NOT temporary)');
        // Note: For security reasons, we don't log the API key.
        //$logger->debug('url=' . $url); // TEMP DEBUG
        $logger->info('poll() BEGIN=' . $this->formatted_date($starttime) . ' END=' . $this->formatted_date($endtime));

        $response = wp_remote_get($url);
        if (is_wp_error($response)) {
            /* @var $response WP_Error */
            $this->poll_result = $response->get_error_message();
            $logger->error($response);
            return false;
        }
        
        $http_code = wp_remote_retrieve_response_code($response);
        if ($http_code != 200) {
            $this->poll_result = 'HTTP Error ' . $http_code . '<br>' . wp_remote_retrieve_body($response);
            $logger->error('HTTP Error ' . $http_code);
            return false;
        }
        
        $data = json_decode(wp_remote_retrieve_body($response));
        $logger->info('Event count=' . count($data->items));
		
        // Start time stays unchanged if there are no events
        $next_starttime = $starttime;
		
        $count = 0;
        $bounce_count = 0;
        foreach ($data->items as $event) {
			// Event structure: https://documentation.mailgun.com/en/latest/api-events.html#event-structure
			
            $count++;
            
            $logger->info( 'Event received #' . $count . ': ' . $event->event . ' ' . $event->recipient . ' at: ' . $this->formatted_date($event->timestamp) );
            
            // Next start time is the time of the last event, so that the next run starts from there
            // Add a millisecond to avoid getting the last event again
            $next_starttime = $event->timestamp + 0.001;

            $user_email = strtolower($event->recipient);
            if (is_null($user_email)) {
                // "Rejected" event has no recipient field ???
                $logger->error("Event does not have a recipient");
                $user_email = $event->message->headers->to; 
                // The "to" field may contain the name, e.g. "Joe <joseph@example.com>"
                $regex_matches = array();
                $regex_rc = preg_match( '.*<(.*)>', $user_email, $regex_matches );
                if (($regex_rc == 1) && (count($regex_matches) == 2)) {
                    $user_email = $regex_matches[1];
                }
                if (is_null($user_email)) {
                    // Unable to find recipient. Skip this event.
                    $logger->error("Event recipient not found in 'to' field: {$event->message->headers->to}");
                    continue;
                }
            }
            $user = $newsletter->get_user($user_email);
            if (!$user) {
                // Recipient not found. Skip this event.
                $logger->error("Event recipient $user_email not found");
                continue;
            }
            $user_id = $user->id;
            
            $tag = $event->tags[0];
            if (is_null($tag)) {
                // Not all events have a tag
                $email_id = 0; 
            } else {
                // Example: "tags": [ "Newsletter 46" ]
                $email_id = intval( str_replace('Newsletter ','',$tag) );
            }            
            
            if ('unsubscribed' == $event->event) {
                // Mark as unsubscribed in the Newsletter database
                $user = $newsletter->set_user_status($user, TNP_User::STATUS_UNSUBSCRIBED);
                $newsletter->add_user_log($user, 'mailgun-unsubscribed');
                $curtime = time();
                $this->query("update " . NEWSLETTER_USERS_TABLE . " set unsub_email_id=$email_id, unsub_time=$curtime where id=$user->id limit 1"); 
            }
            elseif ('failed' == $event->event) {
                if ('suppress-unsubscribe' == $event->reason) {
                    $logger->info('   Suppressed: ' . $event->message->headers->to . ' ' . $event->reason);
					// Make sure the user is marked as unsubscribed
					$user = $newsletter->set_user_status($user, TNP_User::STATUS_UNSUBSCRIBED);
					$newsletter->add_user_log($user, 'suppress-unsubscribe');
                } else {
                    $logger->debug('   Bounce: ' . $event->message->headers->to . ' ' . $event->reason);
                    $bounce_count++;
                    // Record error in the newsletter_sent table
                    if ($email_id != 0) {
                        $this->save_sent( $user_id, $email_id, $event->reason );
                    }
                    // Mark as bounced in the Newsletter database
                    $user = $newsletter->set_user_status($user, TNP_User::STATUS_BOUNCED);
                    $newsletter->add_user_log($user, 'failed');
                }
            }
            elseif ('rejected' == $event->event) {
                $logger->debug('   Bounce: ' . $event->message->headers->to . ' rejected');
                $bounce_count++;
                // Record error in the newsletter_sent table
    			if ($email_id != 0) {
                    $this->save_sent( $user_id, $email_id, $event->reject->reason );
    			}
                // Mark as bounced in the Newsletter database
    			$user = $newsletter->set_user_status($user, TNP_User::STATUS_BOUNCED);
                $newsletter->add_user_log($user, 'rejected');
			}
			elseif ('complained' == $event->event) {
			    $logger->debug('   Bounce: ' . $event->message->headers->to . ' complained');
			    $bounce_count++;
			    // Record error in the newsletter_sent table
			    if ($email_id != 0) {
			        $this->save_sent( $user_id, $email_id, 'complained' );
			    }
			    // Mark as bounced in the Newsletter database
			    $user = $newsletter->set_user_status($user, TNP_User::STATUS_BOUNCED);
			    $newsletter->add_user_log($user, 'complained');
			}
			elseif ('opened' == $event->event) {
                if ($email_id != 0) {
                    $ip = $newsletter->process_ip($event->ip);
                    // TNP adds an entry to the newsletter_stats table by calling add_click with an empty url
                    $logger->debug("   add_click( '', $user_id, $email_id )");
                    $this->add_click('', $user_id, $email_id, $ip, $event->timestamp);
                    $logger->debug("   update_open_value( 1, $user_id, $email_id )");
                    $stats->update_open_value(NewsletterStatistics::SENT_READ, $user_id, $email_id, $ip);
                    $stats->reset_stats_time($email_id);
                }
                $logger->debug("   update_user_last_activity()");
                $newsletter->update_user_last_activity($user);
            }
            elseif ('clicked' == $event->event) {
                if ($email_id != 0) {
                    $ip = $newsletter->process_ip($event->ip);
                    $logger->debug("   add_click( $event->url, $user_id, $email_id )");
                    $this->add_click($event->url, $user_id, $email_id, $ip, $event->timestamp);
                    $logger->debug("   update_open_value( 2, $user_id, $email_id )");
                    $stats->update_open_value(NewsletterStatistics::SENT_CLICK, $user_id, $email_id, $ip);
                    $stats->reset_stats_time($email_id);
                }
                $logger->debug("   update_user_last_activity()");
                $newsletter->update_user_last_activity($user);
                // TNP also updates the user IP in this case
                //$this->update_user_ip($user, $ip);
            } else {
                $logger->debug('   Unhandled event.');
            }
        }

		$logger->debug("Saving next_starttime= $next_starttime " . $this->formatted_date($next_starttime));

        $this->save_last_run($next_starttime);

        return $bounce_count;
    }

    /**************************************** UTILITIES ****************************************/
	    
    /**
     * Format a microseconds timestamp (truncating the microseconds)
     */
    function formatted_date( $timestamp ) {
        $dt = new DateTime();
        $dt->setTimestamp( (int)$timestamp );
        $fdt = $dt->format( 'Y-m-d H:i:s O' );
        return $fdt;
    }  
    
	// Wrapper for Newsletter save_sent_message() function
	function save_sent($user_id, $email_id, $error = '') {
	    //$logger = $this->get_logger();
	    //$logger->debug("save_sent $user_id $email_id $error");
	    
	    // Only fill in the fields that save_sent_message() uses
	    $newsletterEngine = NewsletterEngine::instance();
		$message = (object) [ 'user_id' => $user_id,
							  'email_id' => $email_id,
							  'error' => $error ];
		$newsletterEngine->save_sent_message( $message );
	}
    
    // This is a clone of NewsletterStatistics::add_click(), modified to set the timestamp to the one received from Mailgun
    // and to avoid duplicate entries
    // Note: $ip is assumed to have been processed by Newsletter::process_ip()
    function add_click($url, $user_id, $email_id, $ip, $timestamp) {
               
        // Insert each event only once
        $stats = NewsletterStatistics::instance();
        $dbrc = $stats->query("SELECT id FROM " . NEWSLETTER_STATS_TABLE . " where user_id=$user_id and email_id=$email_id and url='$url'");
        if ($dbrc) {
            return;
        }
        
        // Get timezone configured in WP General Settings
        // See https://wordpress.stackexchange.com/questions/8400/how-to-get-wordpress-time-zone-setting
        $timezone = get_option('timezone_string');
        if ( empty($timezone) ) {
            $offset = get_option('gmt_offset');
            $hours   = (int) $offset;
            $minutes = abs( ( $offset - (int) $offset ) * 60 );
            $timezone  = sprintf( '%+03d:%02d', $hours, $minutes );
        }
        
        // Convert Unix timestamp to local time
        $dt = new DateTime();
        $dt->setTimestamp( (int)$timestamp );
        $dt->setTimezone( new DateTimeZone($timezone) );
        $created = $dt->format('Y-m-d H:i:s');
        
        $stats->insert(NEWSLETTER_STATS_TABLE, array(
            'email_id' => $email_id,
            'user_id' => $user_id,
            'created' => $created,
            'url' => $url,
            'ip' => $ip,
            )
        );
    }

}
