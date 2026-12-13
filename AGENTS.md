# AGENTS.md

Brain Bank: Laravel 13, PHP 8.3, MariaDB. Setup, deploy and rollback are in
`docs/SETUP.md`; the WordPress connector plugin is in `connector/wordpress/`.
The project also covers the client site rfidcanada.com (WordPress on WP
Engine); its recurring procedures are kept here as skills.

## Skills

Each skill is in `.claude/skills/<name>/SKILL.md`.

- `rfid-live-site-fix`: any change on live rfidcanada.com (approval, rollback copy, cache clear, verify set, fixes log).
- `brain-bank-change-to-deploy`: a Brain Bank change from branch to PR, CI, merge, deploy and server check.
- `wp-plugin-zip-release`: version bump, checks and zip for the connector or an RFID custom plugin that Saad uploads to live.
- `rfid-local-to-live-move`: moving Elementor templates, pages, CSS and popups from rfid.local to live.
- `outbound-email-check`: ownership, attribution and review of any email or reply to the client or partners.
