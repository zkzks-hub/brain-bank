<?php
/**
 * Server config. Copy to:
 *
 *   <folder above the web root>/brain-bank-private/config.php
 *
 * On the current hosting that is:
 *   /home/u980201709/domains/honeydew-louse-397902.hostingersite.com/brain-bank-private/config.php
 *
 * Never commit the real file. wp-config.php finds it by looking in the
 * folders above the application and refuses a copy inside the web root.
 */

return array(
	// The one base address. Moving to the company address changes this only.
	'base_url'       => 'https://example.com/path-to-the-app',

	// local, development, staging or production.
	'environment'    => 'development',

	// Product name shown on every screen. Leave empty for the default, Brain Bank.
	'product_name'   => '',

	// Client companies (tenants) are records in the core database, not
	// settings here. See docs/TENANCY.md.

	// Core database: platform accounts, tenants, and every tenant's internal
	// knowledge, reviews and activity log. Each row carries its tenant.
	'db_core'        => array(
		'name'     => '',
		'user'     => '',
		'password' => '',
		'host'     => 'localhost',
	),

	// Public database: approved public facts only, per tenant. Its own user.
	'db_public'      => array(
		'name'     => '',
		'user'     => '',
		'password' => '',
		'host'     => 'localhost',
	),

	// true writes PHP errors to brain-bank-private/logs/debug.log.
	'debug'          => false,
);
