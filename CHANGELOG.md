# Changelog

## 1.0.0

- First release: usermeta rules `user-default-values`, `expired-sessions`,
  `rich-editing-non-editors` and `yoast-profile-updated`.
- Daily WP-Cron run in 20-second batches with follow-up runs, run lock, Tools → Housekeeper
  screen (rule switches, preview, run now, last run) and `wp housekeeper` commands.
- `wp_housekeeper_rules` filter for site-specific rules.
