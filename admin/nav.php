<?php
if (!defined('ABSPATH')) exit;

/** @var NewsletterMailerAddon $this */
/** @var NewsletterControls $controls */
?>
<ul class="tnp-nav">
    <li class="tnp-nav-title"><?php echo esc_html($this->menu_title); ?></li>
    <li><a href="?page=<?php echo $this->index_page; ?>"><?php esc_html_e('Settings', 'newsletter') ?></a></li>
    <li>
        <?php if ($this->enabled) { ?>
            <span class="tnp-badge tnp-badge-green">Enabled</span>
        <?php } else { ?>
            <span class="tnp-badge tnp-badge-orange">Disabled</span>
        <?php } ?>
    </li>
</ul>
<script>
    jQuery(function () {
        jQuery('.tnp-nav a').each(function () {
            if (location.href.indexOf(this.href) >= 0) {
                jQuery(this).parent().addClass('active');
            }
        });
    });
</script>
