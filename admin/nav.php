<?php
/* @var $this NewsletterMailerAddon */
$p = sanitize_key(wp_unslash($_GET['page'] ?? '')); // To prevent to trigger security analysis, but not necessary
global $sfmailgun_fs;
$upgrade_url = $sfmailgun_fs->get_upgrade_url(); // Also used in index.php
?>

<ul class="tnp-nav">
        <li class="tnp-nav-title"><?php echo esc_html($this->menu_title); ?></li>
    <li class="<?php echo $p === $this->index_page ? 'active' : '' ?>"><a href="?page=<?php echo $this->index_page; ?>"><?php esc_html_e('Settings', 'newsletter') ?></a></li>
    <?php if ($this->enabled) { ?>
        <li class="tnp-nav-badge green">Enabled</li>
    <?php } else { ?>
        <li class="tnp-nav-badge orange">Disabled</li>
    <?php } ?>
</ul>
