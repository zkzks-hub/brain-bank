<?php
/**
 * Front controller. Every application screen is served through WordPress,
 * which lives in wp/.
 */
define( 'WP_USE_THEMES', true );
require __DIR__ . '/wp/wp-blog-header.php';
