# Changelog

## 1.0.1

- Member-only rules now go by role: a user qualifies only if all their roles are ticked under
  *Member roles* (Tools → Housekeeper, `wp housekeeper roles`, `wp_housekeeper_member_roles`
  filter). Default: Subscriber. Replaces the user-level + `edit_posts` check, which treated staff
  roles without `level_N` capabilities (e.g. membership-plugin support roles) as subscribers.
- Rule `rich-editing-non-editors` renamed to `rich-editing-members`; rule argument
  `non_editors_only` renamed to `members_only`.

## 1.0.0

- First release: usermeta rules `user-default-values`, `expired-sessions`,
  `rich-editing-non-editors` and `yoast-profile-updated`.
- Daily WP-Cron run in 20-second batches with follow-up runs, run lock, Tools → Housekeeper
  screen (rule switches, preview, run now, last run) and `wp housekeeper` commands.
- `wp_housekeeper_rules` filter for site-specific rules.
