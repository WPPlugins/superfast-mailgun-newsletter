<?php

class SuperfastMailgunMailer extends NewsletterMailer {
        
    function __construct($name, $options = array()) {
        parent::__construct($name, $options);
        // Speed is configured in admin
        $this->speed = $options['max_emails'];
        // Batch size of 1000 was determined empirically to be a reasonable value, but it can be changed by this filter.
        $this->batch_size = apply_filters('sfmailgun_batch_size', 1000);
        // Overrides for testing
        //$this->speed = 360;
        //$this->batch_size = 10;
        add_filter('newsletter_message', [$this, 'hook_newsletter_message'], 10, 3);
    }
    
    function get_description() {
        return 'Superfast Mailgun add-on';
    }
   
    function get_default_mailer() {
        static $default_mailer = null;
        if (!$default_mailer) {            
            $default_mailer = new NewsletterDefaultMailer();
        }
        return $default_mailer;
    }

    function get_api_base() {
        if (!empty($this->options['api_region']) && $this->options['api_region'] == 'eu') {
            $domain = 'api.eu.mailgun.net/v3/';
        } else {
            $domain = 'api.mailgun.net/v3/';
        }
        return $domain;
    }
    
    function get_api_domain() {
        $domain = $this->get_api_base() . $this->options['api_domain'];
        return $domain;
    }
    
    function get_api_url() {
        static $url = null;
        
        if ($url) {
            return $url;
        }
            
        $logger = $this->get_logger();
        $logger->debug('Region ' . $this->options['api_region']);

        $url = 'https://' . $this->get_api_domain();
        
        $logger->debug('API URL: ' . $url);
        return $url;
    }

    /*
     * Stores data associated with each message in the chunk, to avoid DB access
     */
    private $cache = array(); 

    private function cache_clear() {
        $this->cache = array();
    }

    private function cache_store_user($user) {
        if ($user && $user->id) {
            $this->cache[$user->id] = $user;
        }        
    }

    private function cache_get_user($user_id) {
        return $this->cache[$user_id];
    }

    private function cache_store_email($email) {
        $this->cache['email'] = $email;
    }

    private function cache_get_email() {
        return $this->cache['email'];
    }

    /**
     * Stores the user data associated with each message, to avoid DB access
     * 
     * @param TNP_Mailer_Message $message
     * @param TNP_Email $email
     * @param TNP_User $user
     * @return TNP_Mailer_Message
     */
    function hook_newsletter_message($message, $email, $user) {
        $this->cache_store_user($user);
        $this->cache_store_email($email);
        return $message;
    }
         
    /**
     * Sends a message (should be abstract).
     * NOTE: Our implementation of send() supports an array of addresses in $message->to
     *
     * @param TNP_Mailer_Message $message
     * @return bool|WP_Error
     */
    public function send($message) {
        $logger = $this->get_logger();
        // Send transactional messages to the default mailer if option says so
        if (!isset($message->headers['X-Newsletter-Email-Id']) && !$this->options['also_transactional']) {
            $logger->debug('Transactional message to ' . $message->to);
            return $this->get_default_mailer()->send($message);
        }

        return $this->send_to_mailgun($message);
    }



   /**
     * This one should be implemented by specilized classes usually providing paraller sending.
     * @param TNP_Mailer_Message[] $messages
     * @return bool|WP_Error
     */
    protected function send_chunk($messages) {

        $newsletter = Newsletter::instance();
        $logger = $this->get_logger();
        $startsend = microtime(true);

        // We should not get there if the batch size is one, the caller should use "send()". We can get
        // there if the array of messages counts to one, since could be the last of a series of chunks.
        if ($this->batch_size == 1 || count($messages) == 1) {
            $last_result = true;
            foreach ($messages as $message) {
                $r = $this->send($message);
                if (is_wp_error($r)) {
                    $last_result = $r;
                }
            }
            return $last_result;
        }

        $nouser = null;
        $email = $this->cache_get_email();

        $cmsg = new TNP_Mailer_Message();  // common message to be sent to mailgun
        $cmsg->email_id = $email->id;
        $cmsg->subject = $email->subject;
        $cmsg->body = $email->message;
        $cmsg->body_text = $email->message_text;
        
        // Newsletter::build_message() also does this, *before* replace(), for optimization
        $cmsg->body = preg_replace('/data-json=".*?"/is', '', $cmsg->body);
        $cmsg->body = preg_replace('/  +/s', ' ', $cmsg->body);
                
        // Tag translation: https://www.thenewsletterplugin.com/documentation/newsletter-tags
        // First replace all user-specific tags with their Mailgun equivalents and build the dictionary
        $tag_list = array();
        $cmsg->subject = $this->replace_tags($cmsg->subject, $email, $tag_list);
        $cmsg->body = $this->replace_tags($cmsg->body, $email, $tag_list);
        $cmsg->body_text = $this->replace_tags($cmsg->body_text, $email, $tag_list);

        // Then let TNP replace the generic (i.e. user-independen( tags and apply the same filters as TNP (see Newsletter::build_message()),
        // except that we do not pass a specific user
        $cmsg->body = $newsletter->replace($cmsg->body, $nouser, $email); // replace_for_email does not handle a null user
        $body = do_shortcode($cmsg->body);

        $cmsg->body_text = $newsletter->replace($cmsg->body_text, $nouser, $email);
        $cmsg->body_text = apply_filters('newsletter_message_text', $cmsg->body_text, $email, $nouser);  // OBSOLETE? but still in use

        /*** This plugin manages its own statistics
        if ($email->track) {
            $cmsg->body = NewsletterStatistics::instance()->relink($cmsg->body, $email, $nouser, $message);  
        }
        ***/

        if (empty($cmsg->subject)) {
            $cmsg->subject = '[no subject]';
        } else {
            $cmsg->subject = $newsletter->replace($cmsg->subject, $nouser, $email);
        }

        if (!empty($email->options['sender_email'])) {
            $cmsg->from = $email->options['sender_email'];
        } else {
            $cmsg->from = $newsletter->get_sender_email();
        }

        if (!empty($email->options['sender_name'])) {
            $cmsg->from_name = $email->options['sender_name'];
        } else {
            $cmsg->from_name = $newsletter->get_sender_name();
        }

        // Add our headers
        $cmsg->headers = $messages[0]->headers; // any message will do
        $cmsg->headers['X-Mailgun-Track-Opens'] = $email->track ? 'yes' : 'no';
        $cmsg->headers['X-Mailgun-Track-Clicks'] = $email->track ? 'htmlonly' : 'no'; // Could make yes|htmlonly configurable
        
        if (empty( $newsletter->options['disable_unsubscribe_headers'] )) {
            $cmsg->headers = $this->add_unsubscribe_headers($cmsg->headers, $email, $tag_list);
        }

        // Now send the chunk to Mailgun
        
        // Get a PHPMailer so we can use its address formatting function
        $logger->debug('WP version is ' . get_bloginfo( 'version' ));
        if ( version_compare( get_bloginfo( 'version' ), '5.5', '<' ) ) {
            if ( ! class_exists( '\PHPMailer', false ) ) {
                require_once ABSPATH . WPINC . '/class-phpmailer.php';
            }
            $phpmailer = new PHPMailer();
        } else {
            if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer', false ) ) {
                require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            }
            $phpmailer = new \PHPMailer\PHPMailer\PHPMailer();
        }
        $logger->debug('phpmailer class is ' . get_class($phpmailer));
        
        $phpmailer->CharSet = 'UTF-8';       
        
        // Build the to list for this batch
        $cmsg->to = array();
        $users = array();
        foreach ($messages as $m) {
            // Build the list of recipients:  Display Name <someone@example.com>
            $addr = array( $m->to, $m->to_name );
            $cmsg->to[] = $phpmailer->addrFormat($addr);
            // Get user data from cache
            $users[] = $this->cache_get_user($m->user_id);
        }
        
        // Build the recipient-variables json structure
        $recipvars_json = '';
        if (!empty($tag_list)) {
            foreach ($users as $u) {                
                $tagdict = $this->build_tag_dict($tag_list, $u, $email);
                $tagdict_json = wp_json_encode($tagdict);
                $recipvars_json .= ",\"{$u->email}\":{$tagdict_json}";
            }
            // Remove the leading comma
            $recipvars_json = substr($recipvars_json, 1);
        }        
        $recipient_variables =  '{' . $recipvars_json . '}';
        
        // Send the chunk
        $retval = $this->send_to_mailgun($cmsg, $recipient_variables);
        if ($retval !== true) {
            $logger->error('Batch send failed:');
            $logger->error($retval);
            return false;
        }
        
        // Record successful deliveries
        $deltatime = microtime(true);
        foreach ($users as $u) {
            SuperfastMailgunNewsletter::instance()->save_sent($u->id, $email->id);
        }
        $deltatime = microtime(true) - $deltatime;
        $logger->debug("Calling save_sent() took $deltatime seconds");
        
        // Log elapsed time
        $deltatime = microtime(true) - $startsend;
        $logger->info("Successfully sent email {$email->id} to " . count($users) . " subscribers in $deltatime seconds");
        
        $this->cache_clear();
        return true;
    }

    ////////////////// UTILITIES ////////////////////////////////

    // Adds the List-Unsubscribe headers
    // Note that this replaces the List-Unsubscribe header added by TNP
    // Similar to NewsletterUnsubscription::hook_newsletter_message()
    function add_unsubscribe_headers( $headers, $email, &$tag_list ) {
        $logger = $this->get_logger();

        $unsubscription = NewsletterUnsubscription::instance();
        
        if (isset($unsubscription->options['disable_unsubscribe_headers']) && $unsubscription->options['disable_unsubscribe_headers'] == 1) {
            return $headers;
        }
        
        $list_unsubscribe_values = [];
        if (!empty($unsubscription->options['list_unsubscribe_mailto_header'])) {
            $unsubscribe_address = $unsubscription->options['list_unsubscribe_mailto_header'];
            $list_unsubscribe_values[] = "<mailto:$unsubscribe_address?subject=unsubscribe>";
        }

        $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';

        $list_unsubscribe_values[] = $this->replace_tags( '<{list_unsubscribe_url}>', $email, $tag_list );
        $headers['List-Unsubscribe'] = implode(', ', $list_unsubscribe_values);
        $logger->debug('List-Unsubscribe header=' . print_r($headers['List-Unsubscribe'], true));
        
        return $headers;
    }
    
    // Returns the text with TNP tags replaced with mailgun tags and updates the list of tags used in this email
    // See https://www.thenewsletterplugin.com/documentation/newsletter-tags
    function replace_tags($text, $email, &$tag_list) {
        
        // The tags are the keys in $tag_list to ensure they are included only once; the value associated with each key is irrelevant.
        
        // SUBSCRIBER SPECIFIC TAGS
        // Note: TNP also supports some undocumented tags, e.g. last_name=surname, but unfiltered.       
        // Some template variables are supported by Mailgun and don't need to be entered in the tag dictionary,
        //  see https://documentation.mailgun.com/docs/mailgun/user-manual/sending-messages/mailing-lists#template-variables
        // but only recipient_email seems to work, maybe because we're not using Mailgun's mailing list.

        // {id} the subscriber's unique ID
        if (strpos($text, '{id}') !== false) {
            $tag_list['id'] = 1;
            $text = str_replace('{id}', '%recipient.id%', $text);
        }
        // {name} the subscriber's name or first name, it depends on how you use that fields during subscription
        if (strpos($text, '{name}') !== false) {
            $tag_list['name'] = 1;
            $text = str_replace('{name}', '%recipient.name%', $text); 
        }
        // {surname} the subscriber's last name
        if (strpos($text, '{surname}') !== false) {
            $tag_list['surname'] = 1;
            $text = str_replace('{surname}', '%recipient.surname%', $text);
        }
        // {full_name} – a combination of the name and surname
        if (strpos($text, '{full_name}') !== false) {
            $tag_list['full_name'] = 1;
            $text = str_replace('{full_name}', '%recipient.full_name%', $text);
        }
        // {title} the subscriber's title or salutation, like Mr or Mrs, can be configured on the subscription panel
        if (strpos($text, '{title}') !== false) {
            $tag_list['title'] = 1;
            $text = str_replace('{title}', '%recipient.title%', $text);
        }
        // {email} the subscriber's email
        if (strpos($text, '{email}') !== false) {
            // Supported by Mailgun
            $text = str_replace('{email}', '%recipient_email%', $text);
        }     
        // {profile_N} the profile number N as configured on subscription form fields
        for ($i = 1; $i <= NEWSLETTER_PROFILE_MAX; $i++) {
            $pname = 'profile_' . $i;
            $ptag = '{' . $pname . '}';
            if (strpos($text, $ptag) !== false) {
                $tag_list[$pname] = 1;
                $text = str_replace($ptag, "%recipient.{$pname}%", $text);
            }
        }
        // {ip} Not Supported, mainly useful on confirmation email
        // {key} userid-token (undocumented), not directly supported but used in URLs below        
		        
        // SUBSCRIPTION/UNSUBSCRIPTION/PROFILE PAGE PROCESS TAGS
        // See NewsletterModule::build_action_url()
        // {confirm_url} Not supported - to be used only on confirmation email when the double opt-in is used  

        // {unsubscribe_url} to drive the user to the unsubscription page where he's asked to confirm he want to unsubscribe
        if (strpos($text, '{unsubscribe_url}') !== false) {
            $tag_list['unsubscribe_url'] = 1;
            $text = str_replace('{unsubscribe_url}', '%recipient.unsubscribe_url%', $text);        
        }
        // {unsubscribe_url} used to be {unsubscription_url}
       if (strpos($text, '{unsubscription_url}') !== false) {
            $tag_list['unsubscribe_url'] = 1;
            $text = str_replace('{unsubscription_url}', '%recipient.unsubscribe_url%', $text);        
        }
        // {profile_url} points to the profile editing page; 
        if (strpos($text, '{profile_url}') !== false) {
            $tag_list['profile_url'] = 1;
            $text = str_replace('{profile_url}', '%recipient.profile_url%', $text);
        }
        
        // OTHER TAGS
        // {list_unsubscribe_url} is used in the List-Unsubscribe header
        if (strpos($text, '{list_unsubscribe_url}') !== false) {
            $tag_list['list_unsubscribe_url'] = 1;
            $text = str_replace('{list_unsubscribe_url}', '%recipient.list_unsubscribe_url%', $text);
        }
        // {email_subject} is used by template emails
        if (strpos($text, '{email_subject}') !== false) {
            // Recursive call
            $msubject = $this->replace_tags($email->subject, $email, $tag_list);
            $text = str_replace('{email_subject}', $msubject, $text);
        }
        
        return $text;
    }
    
    // Builds a tag dictionary for the given user
    function build_tag_dict($tag_list, $user, $email) {
        
        $newsletter = Newsletter::instance();
        
        $vars = array();
        foreach (array_keys($tag_list) as $t) {
            switch ($t) {
                case 'id':
                    $vars['id'] = $user->id;
                    break;
                case 'name': 
                    $name = apply_filters('newsletter_replace_name', $user->name, $user);
                    $vars['name'] = $name;
                    break;
                case 'surname':
                    $vars['surname'] = $user->surname;
                    break;
                case 'full_name':
                    $vars['full_name'] = trim($user->name . ' ' . $user->surname);
                    break;
                case 'title':
                    $options_profile = NewsletterSubscription::instance()->get_options('profile', $newsletter->get_user_language($user));
                    switch ($user->sex) {
                        case 'm': 
                            $vars['title'] = $options_profile['title_male'];
                            break;
                        case 'f': 
                            $vars['title'] = $options_profile['title_female'];
                            break;
                        case 'n': 
                            $vars['title'] = $options_profile['title_none'];
                            break;
                        default:
                            $vars['title'] = '';
                    }
                    break;
                case 'unsubscribe_url':
                    // Allow unsubscription from an old newsletter
                    $vars['unsubscribe_url'] = $newsletter->build_action_url('u', $user, $email, YEAR_IN_SECONDS);
                    break;
                case 'profile_url':
                    $vars['profile_url'] = $newsletter->build_action_url('p', $user, $email);
                    break;
                case 'list_unsubscribe_url':
                    // Allow unsubscription from an old newsletter
                    $vars['list_unsubscribe_url'] = $newsletter->build_action_url('ocu', $user, $email, YEAR_IN_SECONDS);
                    break;
                default:
                    for ($i = 1; $i <= NEWSLETTER_PROFILE_MAX; $i++) {
                        $pname = 'profile_' . $i;
                        if ($t == $pname) {
                            $vars[$pname] = $user->$pname;
                        }
                    }
            }
        }
        
        //$this->get_logger()->debug("recipvars for {$user->email}=". print_r($vars, true));
        return $vars;
    }

    /**
     * NOTE: This function supports an array of addresses in $message->to
     * 
     * @param TNP_Mailer_Message $message
     * @return \WP_Error|boolean
     */
    private function send_to_mailgun($message, $recipient_variables=null) {
        $logger = $this->get_logger();
                 
        $url = $this->get_api_url() . '/messages';
        
        $args = array(
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( 'api:' . $this->options['api_key'] ),
                ),
            'body' => $this->build_data($message, $recipient_variables),
            'sslverify' => $this->options['verifyssl'],
            'timeout' => 60,
            );
        
        $response = wp_remote_post( $url, $args );  
        //$logger->debug("Http response: " . print_r($response, true));
        if (is_wp_error($response)) {
            $errmsg = $response->get_error_code() . ' - ' . $response->get_error_message();
            $logger->error( $errmsg );
            $message->error = $errmsg; // Used by TNP to log error but $message is not passed by reference
            return $response;
        }
        
        $code = wp_remote_retrieve_response_code( $response );        
        //$logger->debug("Http response code: $code");
        if ($code != 200) {
            $errbody = wp_remote_retrieve_body( $response );
            $logger->error("Http error $code " . print_r($errbody, true));
            $message->error = "Http error $code"; // Used by TNP to log error but not relevant because we run in 'newsletter_send_skip' filter
            return new WP_Error(self::ERROR_GENERIC, "Http error $code", $errbody);
        }
        
        return true;
    }

    /**
     *
     * @param TNP_Mailer_Message $message
     * @return array
     */
    private function build_data($message, $recipient_variables) {
        $logger = $this->get_logger();
        $newsletter = Newsletter::instance();
        
        $data = array();
        
        //$data['o:testmode'] = true; // Make this configurable???
        
        if (is_array($message->to)) {
            $logger->info('Sending message to ' . count($message->to) . ' subscribers');
            // $message->to includes name and email address
            $data['to'] = implode(',', $message->to);
            //$logger->debug('to length=' . strlen($data['to']));
        } else {
            $logger->info("Sending message to {$message->to}");
            // to_name not populated by TNP currently
            $data['to'] = $message->to;
        }
        
        if (!empty($message->body)) {
            $data['html'] = $message->body;
        }
        
        if (!empty($message->body_text)) {
            $data['text'] = $message->body_text;
        }
        
        $data['subject'] = $message->subject;
        
        // Note: class TNP_Mailer_Message does not initialize/declare these properties, but they are populated
        $data['from'] = "{$message->from_name} <{$message->from}>";
        
        if (!empty($newsletter->options['reply_to'])) {
            $data['h:Reply-To'] = $newsletter->options['reply_to'];
        }
        
        foreach($message->headers as $h => $v) {
            if ($h == 'X-Newsletter-Email-Id') {
                $data['o:tag'] = "Newsletter $v";
            }
            elseif ($h == 'X-Mailgun-Track-Opens') {
                $data['o:tracking-opens'] = $v;
            }
            elseif ($h == 'X-Mailgun-Track-Clicks') {
                $data['o:tracking-clicks'] = $v;
            }
            else {
                $logger->debug("Header $h:$v");
                $data["h:$h"] = $v;
            }
        }
        
        if (!empty($recipient_variables)) {
            $logger->debug('recipvars length=' . strlen($recipient_variables));
            $data['recipient-variables'] = $recipient_variables;
        }
        
        /*
        $temp_data = $data;
        $temp_data['to'] = '{' . strlen($data['to']) . ' bytes}';
        $temp_data['recipient-variables'] = '{' . strlen($data['recipient-variables']) . ' bytes}';
        $temp_data['html'] = '{html}';
        $temp_data['text'] = '{text}';
        $logger->debug('request data=' . print_r($temp_data, true));
        */
        
        return $data;
    }
    
}